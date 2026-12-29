//! Massive async concurrency module for the long-lived Tokio sidecar.
//!
//! Demonstrates running 100,000 concurrent 1-second I/O-bound tasks simultaneously inside a single
//! Tokio runtime with low RSS memory, returning verified timing, CPU, and memory telemetry to PHP.

use std::sync::Arc;
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{Duration, Instant};

use serde::{Deserialize, Serialize};
use thiserror::Error;
use tokio::task::JoinSet;

/// Upper bound on concurrent simulated jobs per call.
pub const MAX_JOBS: usize = 250_000;

/// Upper bound on per-job wait duration in milliseconds.
pub const MAX_DELAY_MS: u64 = 60_000;

/// Validation errors for [`run_simulated_io_jobs`].
#[derive(Debug, Error)]
pub enum FanoutError {
    #[error("job count {0} must be between 1 and {MAX_JOBS}")]
    InvalidCount(usize),

    #[error("delay_ms {0} must be between 1 and {MAX_DELAY_MS}")]
    InvalidDelay(u64),

    #[error("a spawned Tokio task failed: {0}")]
    TaskJoin(String),
}

/// Telemetry returned to PHP after all concurrent Tokio tasks complete.
#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct FanoutReport {
    pub completed_jobs: usize,
    pub delay_ms: u64,
    pub wall_ms: f64,
    pub sequential_equivalent_ms: f64,
    pub effective_speedup_x: f64,
    pub jobs_per_second: f64,
    pub cpu_user_ms: f64,
    pub cpu_sys_ms: f64,
    pub cpu_total_ms: f64,
    pub rss_before_mb: f64,
    pub rss_peak_mb: f64,
    pub rss_after_mb: f64,
    pub checksum: u64,
}

/// RAII guard that aborts a spawned background Tokio task if the parent future is dropped or returns early.
struct AbortOnDrop<T>(tokio::task::JoinHandle<T>);

impl<T> Drop for AbortOnDrop<T> {
    fn drop(&mut self) {
        self.0.abort();
    }
}

/// Spawns `count` concurrent Tokio tasks that each wait `delay_ms` milliseconds simultaneously.
///
/// # Errors
///
/// Returns [`FanoutError`] if `count` or `delay_ms` is out of range or a task panics.
pub async fn run_simulated_io_jobs(
    count: usize,
    delay_ms: u64,
) -> Result<FanoutReport, FanoutError> {
    if count == 0 || count > MAX_JOBS {
        return Err(FanoutError::InvalidCount(count));
    }
    if delay_ms == 0 || delay_ms > MAX_DELAY_MS {
        return Err(FanoutError::InvalidDelay(delay_ms));
    }

    let rss_before = current_rss_bytes();
    let peak_rss = Arc::new(AtomicU64::new(rss_before));
    let (cpu_user_start, cpu_sys_start) = cpu_usage_ms();
    let started = Instant::now();

    let wait = Duration::from_millis(delay_ms);
    let mut set = JoinSet::new();

    for idx in 0..count {
        set.spawn(async move {
            tokio::time::sleep(wait).await;
            ((idx as u64).wrapping_mul(2_654_435_761)) ^ delay_ms
        });
        // Periodically yield so large fanout batches do not starve peer RPCs or health checks on small runtimes.
        if idx > 0 && idx.is_multiple_of(1_024) {
            tokio::task::yield_now().await;
        }
    }

    // Measure live RSS immediately after all tasks are spawned and active in memory.
    let after_spawn_rss = current_rss_bytes();
    peak_rss.fetch_max(after_spawn_rss, Ordering::Relaxed);

    // Sample once more mid-wait so peak RSS captures resident memory while all timers are live.
    // RAII AbortOnDrop ensures the sampler task is never leaked if the caller cancels or errors early.
    let sampler_peak = Arc::clone(&peak_rss);
    let half_wait = Duration::from_millis((delay_ms / 2).max(1));
    let mut sampler = AbortOnDrop(tokio::spawn(async move {
        tokio::time::sleep(half_wait).await;
        sampler_peak.fetch_max(current_rss_bytes(), Ordering::Relaxed);
    }));

    let mut completed = 0usize;
    let mut checksum = 0u64;

    while let Some(joined) = set.join_next().await {
        let value = joined.map_err(|error| FanoutError::TaskJoin(error.to_string()))?;
        checksum = checksum.wrapping_add(value);
        completed += 1;
        if completed.is_multiple_of(4_096) {
            tokio::task::yield_now().await;
        }
    }

    let _ = (&mut sampler.0).await;

    let wall_ms = started.elapsed().as_secs_f64() * 1000.0;
    let (cpu_user_end, cpu_sys_end) = cpu_usage_ms();
    let rss_after = current_rss_bytes();
    let rss_peak = peak_rss.load(Ordering::Relaxed).max(rss_after);

    let cpu_user_ms = (cpu_user_end - cpu_user_start).max(0.0);
    let cpu_sys_ms = (cpu_sys_end - cpu_sys_start).max(0.0);
    let cpu_total_ms = cpu_user_ms + cpu_sys_ms;

    let sequential_equivalent_ms = (completed as f64) * (delay_ms as f64);
    let effective_speedup_x = sequential_equivalent_ms / wall_ms.max(0.001);
    let jobs_per_second = (completed as f64) / (wall_ms / 1000.0).max(0.000_001);

    // Mask to 63 bits so JSON deserialization into PHP's signed 64-bit `int` never overflows to float.
    let checksum = checksum & (i64::MAX as u64);

    Ok(FanoutReport {
        completed_jobs: completed,
        delay_ms,
        wall_ms,
        sequential_equivalent_ms,
        effective_speedup_x,
        jobs_per_second,
        cpu_user_ms,
        cpu_sys_ms,
        cpu_total_ms,
        rss_before_mb: bytes_to_mb(rss_before),
        rss_peak_mb: bytes_to_mb(rss_peak),
        rss_after_mb: bytes_to_mb(rss_after),
        checksum,
    })
}

fn bytes_to_mb(bytes: u64) -> f64 {
    (bytes as f64) / (1024.0 * 1024.0)
}

fn cpu_usage_ms() -> (f64, f64) {
    #[cfg(unix)]
    {
        let mut usage: libc::rusage = unsafe { std::mem::zeroed() };
        let rc = unsafe { libc::getrusage(libc::RUSAGE_SELF, &raw mut usage) };
        if rc != 0 {
            return (0.0, 0.0);
        }
        let user_ms =
            (usage.ru_utime.tv_sec as f64) * 1000.0 + (usage.ru_utime.tv_usec as f64) / 1000.0;
        let sys_ms =
            (usage.ru_stime.tv_sec as f64) * 1000.0 + (usage.ru_stime.tv_usec as f64) / 1000.0;
        (user_ms, sys_ms)
    }
    #[cfg(not(unix))]
    {
        (0.0, 0.0)
    }
}

/// Returns current process resident set size (RSS) in bytes.
#[must_use]
pub fn current_rss_bytes() -> u64 {
    #[cfg(target_os = "macos")]
    {
        // macOS `mach_task_basic_info` provides live resident bytes rather than peak-only ru_maxrss.
        #[repr(C)]
        struct TimeValueT {
            seconds: i32,
            microseconds: i32,
        }

        #[repr(C)]
        struct MachTaskBasicInfo {
            virtual_size: u64,
            resident_size: u64,
            resident_size_max: u64,
            user_time: TimeValueT,
            system_time: TimeValueT,
            policy: i32,
            suspend_count: i32,
        }

        const MACH_TASK_BASIC_INFO: u32 = 20;

        unsafe extern "C" {
            static mach_task_self_: u32;
            fn task_info(
                target_task: u32,
                flavor: u32,
                task_info_out: *mut MachTaskBasicInfo,
                task_info_out_cnt: *mut u32,
            ) -> i32;
        }

        let mut info = std::mem::MaybeUninit::<MachTaskBasicInfo>::zeroed();
        let mut count =
            u32::try_from(std::mem::size_of::<MachTaskBasicInfo>() / std::mem::size_of::<u32>())
                .unwrap_or(0);

        let kr = unsafe {
            task_info(
                mach_task_self_,
                MACH_TASK_BASIC_INFO,
                info.as_mut_ptr(),
                &raw mut count,
            )
        };
        if kr == 0 {
            return unsafe { info.assume_init() }.resident_size;
        }
        0
    }
    #[cfg(target_os = "linux")]
    {
        static PAGE_SIZE: std::sync::OnceLock<u64> = std::sync::OnceLock::new();
        if let Ok(statm) = std::fs::read_to_string("/proc/self/statm")
            && let Some(pages) = statm
                .split_whitespace()
                .nth(1)
                .and_then(|s| s.parse::<u64>().ok())
        {
            let page_size = *PAGE_SIZE.get_or_init(|| {
                let raw = unsafe { libc::sysconf(libc::_SC_PAGESIZE) };
                u64::try_from(raw).unwrap_or(0)
            });
            if page_size > 0 {
                return pages.saturating_mul(page_size);
            }
        }
        0
    }
    #[cfg(target_os = "windows")]
    {
        #[repr(C)]
        #[allow(dead_code)]
        struct ProcessMemoryCounters {
            cb: u32,
            page_fault_count: u32,
            peak_working_set_size: usize,
            working_set_size: usize,
            quota_peak_paged_pool_usage: usize,
            quota_paged_pool_usage: usize,
            quota_peak_non_paged_pool_usage: usize,
            quota_non_paged_pool_usage: usize,
            pagefile_usage: usize,
            peak_pagefile_usage: usize,
        }

        #[link(name = "kernel32")]
        unsafe extern "system" {
            fn GetCurrentProcess() -> *mut std::ffi::c_void;
            fn K32GetProcessMemoryInfo(
                process: *mut std::ffi::c_void,
                ppsmem_counters: *mut ProcessMemoryCounters,
                cb: u32,
            ) -> i32;
        }

        let cb = u32::try_from(std::mem::size_of::<ProcessMemoryCounters>()).unwrap_or(0);
        let mut counters = ProcessMemoryCounters {
            cb,
            page_fault_count: 0,
            peak_working_set_size: 0,
            working_set_size: 0,
            quota_peak_paged_pool_usage: 0,
            quota_paged_pool_usage: 0,
            quota_peak_non_paged_pool_usage: 0,
            quota_non_paged_pool_usage: 0,
            pagefile_usage: 0,
            peak_pagefile_usage: 0,
        };

        let ok = unsafe { K32GetProcessMemoryInfo(GetCurrentProcess(), &raw mut counters, cb) };
        if ok != 0 {
            return counters.working_set_size as u64;
        }
        0
    }
    #[cfg(not(any(target_os = "macos", target_os = "linux", target_os = "windows")))]
    {
        0
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[tokio::test(flavor = "multi_thread", worker_threads = 4)]
    async fn runs_ten_thousand_concurrent_tasks_far_faster_than_sequential() {
        let report = run_simulated_io_jobs(10_000, 50)
            .await
            .expect("10,000 concurrent tasks should finish cleanly");

        assert_eq!(report.completed_jobs, 10_000);
        assert_eq!(report.delay_ms, 50);
        // Sequential would be 500,000ms (500s); concurrent finishes in well under 1s.
        assert!(
            report.wall_ms < 1_000.0,
            "expected 10,000 50ms tasks under 1000ms, got {:.1}ms",
            report.wall_ms
        );
        assert!(report.effective_speedup_x > 500.0);
        assert!(report.rss_peak_mb > 0.0);
        assert!(
            report.checksum <= i64::MAX as u64,
            "checksum {} must fit in signed 64-bit PHP int",
            report.checksum
        );
    }

    #[tokio::test]
    async fn validates_bounds() {
        assert!(matches!(
            run_simulated_io_jobs(0, 100).await,
            Err(FanoutError::InvalidCount(0))
        ));
        assert!(matches!(
            run_simulated_io_jobs(MAX_JOBS + 1, 100).await,
            Err(FanoutError::InvalidCount(_))
        ));
        assert!(matches!(
            run_simulated_io_jobs(10, 0).await,
            Err(FanoutError::InvalidDelay(0))
        ));
    }
}
