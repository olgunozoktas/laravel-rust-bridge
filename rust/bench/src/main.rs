//! Direct Rust core benchmark calling `bridge_image_variants::generate_webp_variants`
//! without PHP or FFI overhead, measuring wall-clock latency, p95 latency, and process CPU time.

use std::env;
use std::fs;
use std::path::PathBuf;
use std::process::ExitCode;
use std::time::Instant;

use bridge_image_variants::{DEFAULT_QUALITY, DEFAULT_WIDTHS, generate_webp_variants};
use serde::Serialize;

#[derive(Debug)]
struct Args {
    fixture: PathBuf,
    iterations: usize,
    warmup: usize,
    widths: Vec<u32>,
    quality: u8,
}

#[derive(Debug, Serialize)]
struct VariantSummary {
    width: u32,
    height: u32,
    size_bytes: usize,
}

#[derive(Debug, Serialize)]
struct BenchReport {
    tier: &'static str,
    iterations: usize,
    warmup: usize,
    fixture_bytes: usize,
    source_width: u32,
    source_height: u32,
    quality: u8,
    variants: Vec<VariantSummary>,
    total_wall_ms: f64,
    mean_wall_ms: f64,
    median_wall_ms: f64,
    p95_wall_ms: f64,
    min_wall_ms: f64,
    max_wall_ms: f64,
    cpu_user_ms: f64,
    cpu_sys_ms: f64,
    cpu_total_ms: f64,
    cpu_per_iter_ms: f64,
}

fn parse_args() -> Result<Args, String> {
    let mut fixture: Option<PathBuf> = None;
    let mut iterations = 20usize;
    let mut warmup = 3usize;
    let mut widths = DEFAULT_WIDTHS.to_vec();
    let mut quality = DEFAULT_QUALITY;

    let mut args = env::args().skip(1);
    while let Some(arg) = args.next() {
        match arg.as_str() {
            "--fixture" => {
                let value = args.next().ok_or("--fixture requires a path")?;
                fixture = Some(PathBuf::from(value));
            }
            "--iterations" => {
                let value = args.next().ok_or("--iterations requires an integer")?;
                iterations = value
                    .parse()
                    .map_err(|_| format!("invalid --iterations: {value}"))?;
            }
            "--warmup" => {
                let value = args.next().ok_or("--warmup requires an integer")?;
                warmup = value
                    .parse()
                    .map_err(|_| format!("invalid --warmup: {value}"))?;
            }
            "--widths" => {
                let value = args
                    .next()
                    .ok_or("--widths requires comma-separated integers")?;
                widths = value
                    .split(',')
                    .map(|part| {
                        part.trim()
                            .parse::<u32>()
                            .map_err(|_| format!("invalid width: {part}"))
                    })
                    .collect::<Result<Vec<_>, _>>()?;
            }
            "--quality" => {
                let value = args.next().ok_or("--quality requires 1..=100")?;
                quality = value
                    .parse()
                    .map_err(|_| format!("invalid --quality: {value}"))?;
            }
            other => return Err(format!("unknown argument: {other}")),
        }
    }

    let fixture = fixture.ok_or("--fixture <path> is required")?;
    if iterations == 0 {
        return Err("--iterations must be >= 1".to_owned());
    }

    Ok(Args {
        fixture,
        iterations,
        warmup,
        widths,
        quality,
    })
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

fn percentile(sorted: &[f64], pct: f64) -> f64 {
    if sorted.is_empty() {
        return 0.0;
    }
    let rank = ((pct / 100.0) * (sorted.len() as f64)).ceil() as usize;
    let index = rank.saturating_sub(1).min(sorted.len() - 1);
    sorted[index]
}

fn main() -> ExitCode {
    let args = match parse_args() {
        Ok(parsed) => parsed,
        Err(error) => {
            eprintln!("error: {error}");
            return ExitCode::from(2);
        }
    };

    let bytes = match fs::read(&args.fixture) {
        Ok(data) => data,
        Err(error) => {
            eprintln!(
                "error: failed to read fixture {}: {error}",
                args.fixture.display()
            );
            return ExitCode::FAILURE;
        }
    };

    for _ in 0..args.warmup {
        if let Err(error) = generate_webp_variants(&bytes, &args.widths, args.quality) {
            eprintln!("warmup error: {error}");
            return ExitCode::FAILURE;
        }
    }

    let mut samples_ms = Vec::with_capacity(args.iterations);
    let mut last_batch = None;

    let (cpu_user_start, cpu_sys_start) = cpu_usage_ms();
    let total_started = Instant::now();

    for _ in 0..args.iterations {
        let iter_started = Instant::now();
        let batch = match generate_webp_variants(&bytes, &args.widths, args.quality) {
            Ok(batch) => batch,
            Err(error) => {
                eprintln!("benchmark error: {error}");
                return ExitCode::FAILURE;
            }
        };
        samples_ms.push(iter_started.elapsed().as_secs_f64() * 1000.0);
        last_batch = Some(batch);
    }

    let total_wall_ms = total_started.elapsed().as_secs_f64() * 1000.0;
    let (cpu_user_end, cpu_sys_end) = cpu_usage_ms();

    let batch = last_batch.expect("iterations >= 1");
    samples_ms.sort_by(|a, b| a.total_cmp(b));

    let sum_ms: f64 = samples_ms.iter().sum();
    let mean_wall_ms = sum_ms / (samples_ms.len() as f64);
    let median_wall_ms = percentile(&samples_ms, 50.0);
    let p95_wall_ms = percentile(&samples_ms, 95.0);
    let min_wall_ms = samples_ms[0];
    let max_wall_ms = *samples_ms.last().expect("non-empty");

    let cpu_user_ms = (cpu_user_end - cpu_user_start).max(0.0);
    let cpu_sys_ms = (cpu_sys_end - cpu_sys_start).max(0.0);
    let cpu_total_ms = cpu_user_ms + cpu_sys_ms;

    let report = BenchReport {
        tier: "direct_rust",
        iterations: args.iterations,
        warmup: args.warmup,
        fixture_bytes: bytes.len(),
        source_width: batch.source_width,
        source_height: batch.source_height,
        quality: args.quality,
        variants: batch
            .variants
            .iter()
            .map(|v| VariantSummary {
                width: v.width,
                height: v.height,
                size_bytes: v.bytes.len(),
            })
            .collect(),
        total_wall_ms,
        mean_wall_ms,
        median_wall_ms,
        p95_wall_ms,
        min_wall_ms,
        max_wall_ms,
        cpu_user_ms,
        cpu_sys_ms,
        cpu_total_ms,
        cpu_per_iter_ms: cpu_total_ms / (args.iterations as f64),
    };

    match serde_json::to_string_pretty(&report) {
        Ok(json) => {
            println!("{json}");
            ExitCode::SUCCESS
        }
        Err(error) => {
            eprintln!("serialization error: {error}");
            ExitCode::FAILURE
        }
    }
}
