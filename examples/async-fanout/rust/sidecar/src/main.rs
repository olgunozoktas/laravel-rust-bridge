//! Standalone example Tokio sidecar hosting the `async-fanout` module on top of
//! the reusable `laravel_rust_bridge_sidecar` runtime library.

mod module;

use std::env;
use std::process::ExitCode;
use std::sync::Arc;

use laravel_rust_bridge_sidecar::{
    COMMON_USAGE, CommonOptions, MAX_LINE_BYTES, ModuleRegistry, serve_with_config,
};
use module::AsyncFanoutModule;
use serde_json::json;

/// What the command line asks for.
#[derive(Debug, PartialEq, Eq)]
enum Command {
    Run(CommonOptions),
    Help,
}

/// Parses the arguments after the program name. `env` reads an environment variable.
fn parse_args(
    args: impl IntoIterator<Item = String>,
    env: &dyn Fn(&str) -> Option<String>,
) -> Result<Command, String> {
    let mut options = CommonOptions::new("tcp://127.0.0.1:7879", env);
    let mut args = args.into_iter();

    while let Some(arg) = args.next() {
        if arg == "--help" || arg == "-h" {
            return Ok(Command::Help);
        }
        if !options.accept(&arg, &mut args, env)? {
            return Err(format!("unknown argument: {arg}"));
        }
    }

    Ok(Command::Run(options))
}

fn main() -> ExitCode {
    let options = match parse_args(env::args().skip(1), &|name| env::var(name).ok()) {
        Ok(Command::Run(options)) => options,
        Ok(Command::Help) => {
            println!(
                "Usage: laravel-rust-async-fanout-sidecar [OPTIONS]\nOptions:\n  \
                 --listen <tcp://127.0.0.1:7879 | unix:///path.sock>\n{COMMON_USAGE}"
            );
            return ExitCode::SUCCESS;
        }
        Err(message) => {
            eprintln!("error: {message}");
            return ExitCode::from(2);
        }
    };

    let runtime = match options.build_runtime() {
        Ok(runtime) => runtime,
        Err(error) => {
            eprintln!("sidecar error: cannot start the Tokio runtime: {error}");
            return ExitCode::FAILURE;
        }
    };

    let security_summary = json!({
        "max_connections": options.max_connections,
        "max_frame_bytes": MAX_LINE_BYTES,
        "worker_threads": options.worker_threads,
    });
    let registry = Arc::new(
        ModuleRegistry::new(options.auth_guard(), security_summary).register(AsyncFanoutModule),
    );

    match runtime.block_on(serve_with_config(&options.server_config(), registry)) {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("sidecar error: {error}");
            ExitCode::FAILURE
        }
    }
}

#[cfg(test)]
mod cli_tests;
