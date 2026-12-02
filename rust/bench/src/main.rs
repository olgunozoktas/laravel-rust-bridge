//! Direct Rust core benchmark harness + high-concurrency local HTTP benchmark server.
//!
//! Modes:
//! 1. Image benchmark (default): `--fixture <path> [--iterations N] [--warmup W] [--widths 768,960,1536] [--quality 80] [--effort 4] [--profile]`
//! 2. Local async HTTP server: `--http-server [--listen 127.0.0.1:0]`

use std::env;
use std::fs;
use std::io::{self, Write};
use std::path::PathBuf;
use std::process::ExitCode;
use std::time::{Duration, Instant};

use bridge_image_variants::{
    DEFAULT_EFFORT, DEFAULT_QUALITY, DEFAULT_WIDTHS, generate_webp_variants_with_effort,
    profile_webp_variants,
};
use serde::Serialize;
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::TcpListener;

#[derive(Debug)]
enum Mode {
    ImageBench(ImageArgs),
    HttpServer { listen: String },
}

#[derive(Debug)]
struct ImageArgs {
    fixture: PathBuf,
    iterations: usize,
    warmup: usize,
    widths: Vec<u32>,
    quality: u8,
    effort: u8,
    profile: bool,
}

#[derive(Debug, Serialize)]
struct VariantSummary {
    width: u32,
    height: u32,
    size_bytes: usize,
}

#[derive(Debug, Serialize)]
struct StageSummary {
    decode_ms: f64,
    variants: Vec<VariantStageJson>,
    sequential_total_ms: f64,
}

#[derive(Debug, Serialize)]
struct VariantStageJson {
    width: u32,
    height: u32,
    resize_ms: f64,
    encode_ms: f64,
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
    effort: u8,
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
    #[serde(skip_serializing_if = "Option::is_none")]
    stage_profile: Option<StageSummary>,
}

fn parse_args() -> Result<Mode, String> {
    let mut http_server = false;
    let mut listen = "127.0.0.1:0".to_owned();
    let mut fixture: Option<PathBuf> = None;
    let mut iterations = 20usize;
    let mut warmup = 3usize;
    let mut widths = DEFAULT_WIDTHS.to_vec();
    let mut quality = DEFAULT_QUALITY;
    let mut effort = DEFAULT_EFFORT;
    let mut profile = false;

    let mut args = env::args().skip(1);
    while let Some(arg) = args.next() {
        match arg.as_str() {
            "--http-server" => {
                http_server = true;
            }
            "--listen" => {
                listen = args.next().ok_or("--listen requires host:port")?;
            }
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
            "--effort" => {
                let value = args.next().ok_or("--effort requires 0..=6")?;
                effort = value
                    .parse()
                    .map_err(|_| format!("invalid --effort: {value}"))?;
            }
            "--profile" => {
                profile = true;
            }
            other => return Err(format!("unknown argument: {other}")),
        }
    }

    if http_server {
        return Ok(Mode::HttpServer { listen });
    }

    let fixture = fixture.ok_or("--fixture <path> is required (or pass --http-server)")?;
    if iterations == 0 {
        return Err("--iterations must be >= 1".to_owned());
    }

    Ok(Mode::ImageBench(ImageArgs {
        fixture,
        iterations,
        warmup,
        widths,
        quality,
        effort,
        profile,
    }))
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

fn run_http_server(listen: &str) -> ExitCode {
    let runtime = match tokio::runtime::Builder::new_multi_thread()
        .enable_all()
        .build()
    {
        Ok(rt) => rt,
        Err(error) => {
            eprintln!("failed to create Tokio runtime: {error}");
            return ExitCode::FAILURE;
        }
    };

    let result: io::Result<()> = runtime.block_on(async move {
        let listener = TcpListener::bind(listen).await?;
        let addr = listener.local_addr()?;
        println!("READY http://{addr}");
        io::stdout().flush()?;

        loop {
            let (mut socket, _) = listener.accept().await?;
            let _ = socket.set_nodelay(true);

            tokio::spawn(async move {
                let mut buf = vec![0u8; 8192];
                // Support HTTP/1.1 keep-alive so connection-pooled clients can reuse sockets.
                loop {
                    let Ok(n) = socket.read(&mut buf).await else {
                        break;
                    };
                    if n == 0 {
                        break;
                    }

                    let req = String::from_utf8_lossy(&buf[..n]);
                    let first_line = req.lines().next().unwrap_or("");
                    let mut parts = first_line.split_whitespace();
                    let method = parts.next().unwrap_or("GET");
                    let path = parts.next().unwrap_or("/");
                    let wants_close = req
                        .lines()
                        .any(|line| line.to_ascii_lowercase().starts_with("connection: close"));

                    let (delay_ms, item_id) = parse_delay_path(path);
                    if delay_ms > 0 {
                        tokio::time::sleep(Duration::from_millis(delay_ms)).await;
                    }

                    let body = format!(
                        r#"{{"id":"{item_id}","delay_ms":{delay_ms},"method":"{method}"}}"#
                    );
                    let conn_header = if wants_close { "close" } else { "keep-alive" };
                    let response = format!(
                        "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: {conn_header}\r\n\r\n{}",
                        body.len(),
                        body
                    );

                    if socket.write_all(response.as_bytes()).await.is_err() {
                        break;
                    }
                    if wants_close {
                        break;
                    }
                }
            });
        }
    });

    match result {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("http server error: {error}");
            ExitCode::FAILURE
        }
    }
}

fn parse_delay_path(path: &str) -> (u64, &str) {
    let trimmed = path.trim_start_matches('/');
    let mut segments = trimmed.split('/');
    if segments.next() == Some("delay")
        && let Some(ms_raw) = segments.next()
        && let Ok(ms) = ms_raw.parse::<u64>()
    {
        let id = segments.next().unwrap_or("item");
        return (ms, id);
    }
    (0, "ok")
}

fn main() -> ExitCode {
    let mode = match parse_args() {
        Ok(parsed) => parsed,
        Err(error) => {
            eprintln!("error: {error}");
            return ExitCode::from(2);
        }
    };

    let args = match mode {
        Mode::HttpServer { listen } => return run_http_server(&listen),
        Mode::ImageBench(args) => args,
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
        if let Err(error) =
            generate_webp_variants_with_effort(&bytes, &args.widths, args.quality, args.effort)
        {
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
        let batch = match generate_webp_variants_with_effort(
            &bytes,
            &args.widths,
            args.quality,
            args.effort,
        ) {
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

    let stage_profile = if args.profile {
        match profile_webp_variants(&bytes, &args.widths, args.quality, args.effort) {
            Ok((_, p)) => Some(StageSummary {
                decode_ms: p.decode_ms,
                variants: p
                    .variants
                    .into_iter()
                    .map(|v| VariantStageJson {
                        width: v.width,
                        height: v.height,
                        resize_ms: v.resize_ms,
                        encode_ms: v.encode_ms,
                        size_bytes: v.size_bytes,
                    })
                    .collect(),
                sequential_total_ms: p.total_ms,
            }),
            Err(_) => None,
        }
    } else {
        None
    };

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
        effort: args.effort,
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
        stage_profile,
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
