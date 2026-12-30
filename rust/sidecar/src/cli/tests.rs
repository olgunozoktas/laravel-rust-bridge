use std::time::Duration;

use super::{CommonOptions, DEFAULT_WORKER_THREADS, MAX_WORKER_THREADS};

fn no_env(_: &str) -> Option<String> {
    None
}

fn args(values: &[&str]) -> std::vec::IntoIter<String> {
    values
        .iter()
        .map(|v| (*v).to_owned())
        .collect::<Vec<_>>()
        .into_iter()
}

/// Feeds every flag of `values` to `accept`, the way a binary does.
fn accept_all(
    options: &mut CommonOptions,
    values: &[&str],
    env: &dyn Fn(&str) -> Option<String>,
) -> Result<(), String> {
    let mut rest = args(values);
    while let Some(flag) = rest.next() {
        if !options.accept(&flag, &mut rest, env)? {
            return Err(format!("not shared: {flag}"));
        }
    }
    Ok(())
}

#[test]
fn defaults_use_two_workers_and_the_given_listen_address() {
    let options = CommonOptions::new("tcp://127.0.0.1:7000", &no_env);

    assert_eq!(options.listen, "tcp://127.0.0.1:7000");
    assert_eq!(options.worker_threads, DEFAULT_WORKER_THREADS);
    assert_eq!(DEFAULT_WORKER_THREADS, 2);
    assert_eq!(options.auth_token, None);
    assert!(!options.allow_unauthenticated_network);
    assert_eq!(options.max_connections, 256);
    assert_eq!(options.idle_timeout_ms, 60_000);
}

#[test]
fn tokio_worker_threads_sets_the_default_and_an_invalid_value_is_ignored() {
    let six = |name: &str| (name == "TOKIO_WORKER_THREADS").then(|| "6".to_owned());
    assert_eq!(
        CommonOptions::new("tcp://127.0.0.1:1", &six).worker_threads,
        6
    );

    for bad in ["0", "abc", "", "1025"] {
        let env = move |name: &str| (name == "TOKIO_WORKER_THREADS").then(|| bad.to_owned());
        assert_eq!(
            CommonOptions::new("tcp://127.0.0.1:1", &env).worker_threads,
            DEFAULT_WORKER_THREADS,
            "value {bad:?}"
        );
    }
}

#[test]
fn the_worker_threads_flag_wins_over_the_environment() {
    let six = |name: &str| (name == "TOKIO_WORKER_THREADS").then(|| "6".to_owned());
    let mut options = CommonOptions::new("tcp://127.0.0.1:1", &six);
    accept_all(&mut options, &["--worker-threads", "3"], &six).unwrap();
    assert_eq!(options.worker_threads, 3);

    accept_all(&mut options, &["--worker-threads", "1"], &six).unwrap();
    assert_eq!(options.worker_threads, 1);

    let max = MAX_WORKER_THREADS.to_string();
    accept_all(&mut options, &["--worker-threads", &max], &six).unwrap();
    assert_eq!(options.worker_threads, MAX_WORKER_THREADS);
}

#[test]
fn the_worker_threads_flag_refuses_zero_too_many_and_text() {
    let too_many = (MAX_WORKER_THREADS + 1).to_string();
    for bad in ["0", too_many.as_str(), "two", "-1"] {
        let mut options = CommonOptions::new("tcp://127.0.0.1:1", &no_env);
        let error = accept_all(&mut options, &["--worker-threads", bad], &no_env).unwrap_err();
        assert!(
            error.starts_with(&format!("invalid --worker-threads value: {bad}")),
            "{error}"
        );
        assert_eq!(options.worker_threads, DEFAULT_WORKER_THREADS);
    }
}

#[test]
fn reads_every_shared_flag() {
    let env = |name: &str| (name == "SIDECAR_TOKEN").then(|| "s3cret".to_owned());
    let mut options = CommonOptions::new("tcp://127.0.0.1:1", &no_env);

    accept_all(
        &mut options,
        &[
            "--listen",
            "unix:///run/s.sock",
            "--auth-token-env",
            "SIDECAR_TOKEN",
            "--allow-unauthenticated-network",
            "--max-connections",
            "8",
            "--idle-timeout-ms",
            "250",
            "--worker-threads",
            "4",
        ],
        &env,
    )
    .unwrap();

    assert_eq!(options.listen, "unix:///run/s.sock");
    assert_eq!(options.auth_token.as_deref(), Some("s3cret"));
    assert!(options.allow_unauthenticated_network);
    assert_eq!(options.max_connections, 8);
    assert_eq!(options.idle_timeout_ms, 250);
    assert_eq!(options.worker_threads, 4);
}

#[test]
fn an_unknown_flag_is_left_to_the_binary_and_its_value_stays_unread() {
    let mut options = CommonOptions::new("tcp://127.0.0.1:1", &no_env);
    let before = options.clone();
    let mut rest = args(&["value"]);

    assert_eq!(
        options.accept("--timeout-ms", &mut rest, &no_env),
        Ok(false)
    );
    assert_eq!(rest.next().as_deref(), Some("value"));
    assert_eq!(options, before);
}

#[test]
fn missing_and_invalid_values_give_a_clear_message() {
    let cases: [(&[&str], &str); 7] = [
        (&["--listen"], "--listen requires a value"),
        (
            &["--auth-token-env"],
            "--auth-token-env requires an env var name",
        ),
        (
            &["--max-connections"],
            "--max-connections requires an integer",
        ),
        (
            &["--max-connections", "0"],
            "--max-connections must be >= 1",
        ),
        (
            &["--max-connections", "x"],
            "invalid --max-connections value: x",
        ),
        (
            &["--idle-timeout-ms", "soon"],
            "invalid --idle-timeout-ms value: soon",
        ),
        (
            &["--worker-threads"],
            "--worker-threads requires an integer",
        ),
    ];

    for (values, expected) in cases {
        let mut options = CommonOptions::new("tcp://127.0.0.1:1", &no_env);
        let error = accept_all(&mut options, values, &no_env).unwrap_err();
        assert!(error.starts_with(expected), "{values:?}: {error}");
    }
}

#[test]
fn the_auth_token_variable_must_exist_and_hold_text() {
    let mut options = CommonOptions::new("tcp://127.0.0.1:1", &no_env);
    assert_eq!(
        accept_all(&mut options, &["--auth-token-env", "MISSING"], &no_env),
        Err("environment variable `MISSING` is not set for --auth-token-env".to_owned())
    );

    let blank = |_: &str| Some("   ".to_owned());
    assert_eq!(
        accept_all(&mut options, &["--auth-token-env", "BLANK"], &blank),
        Err("environment variable `BLANK` cannot be empty".to_owned())
    );
    assert_eq!(options.auth_token, None);
}

#[test]
fn server_config_and_auth_guard_follow_the_options() {
    let mut options = CommonOptions::new("tcp://127.0.0.1:1", &no_env);
    options.idle_timeout_ms = 10;
    options.max_connections = 3;

    let server = options.server_config();
    assert_eq!(server.listen, "tcp://127.0.0.1:1");
    assert_eq!(server.max_connections, 3);
    assert_eq!(server.idle_timeout, Duration::from_secs(1));
    assert!(!server.allow_unauthenticated_network);
    assert!(!options.auth_guard().is_enabled());

    options.idle_timeout_ms = 2_500;
    options.auth_token = Some("tok".to_owned());
    assert_eq!(
        options.server_config().idle_timeout,
        Duration::from_millis(2_500)
    );
    let guard = options.auth_guard();
    assert!(guard.is_enabled());
    assert!(guard.verify(Some("tok")));
    assert!(!guard.verify(Some("other")));
}

#[test]
fn debug_output_redacts_the_token() {
    let mut options = CommonOptions::new("tcp://127.0.0.1:1", &no_env);
    options.auth_token = Some("top-secret-token".to_owned());

    let rendered = format!("{options:?}");
    assert!(!rendered.contains("top-secret-token"), "{rendered}");
    assert!(rendered.contains("[REDACTED]"), "{rendered}");
}

#[test]
fn the_runtime_has_the_requested_worker_count() {
    let mut options = CommonOptions::new("tcp://127.0.0.1:1", &no_env);
    options.worker_threads = 3;

    let runtime = options.build_runtime().unwrap();
    assert_eq!(runtime.metrics().num_workers(), 3);
    assert_eq!(runtime.block_on(async { 40 + 2 }), 42);
}

#[test]
fn v070_validates_max_connections_upper_bound_max_frame_response_bytes_and_take_auth_guard() {
    use crate::server::{MAX_CONNECTIONS, MIN_MAX_RESPONSE_BYTES};

    let mut options = CommonOptions::new("tcp://127.0.0.1:1", &no_env);

    // --max-connections upper bound
    let too_many = (MAX_CONNECTIONS + 1).to_string();
    let err = accept_all(&mut options, &["--max-connections", &too_many], &no_env).unwrap_err();
    assert!(err.contains("<= 65535"), "{err}");

    let max_ok = MAX_CONNECTIONS.to_string();
    accept_all(&mut options, &["--max-connections", &max_ok], &no_env).unwrap();
    assert_eq!(options.max_connections, MAX_CONNECTIONS);

    // --max-frame-response-bytes lower bound
    let too_small = (MIN_MAX_RESPONSE_BYTES - 1).to_string();
    let err = accept_all(
        &mut options,
        &["--max-frame-response-bytes", &too_small],
        &no_env,
    )
    .unwrap_err();
    assert!(err.contains(">= 512"), "{err}");

    accept_all(
        &mut options,
        &["--max-frame-response-bytes", "65536"],
        &no_env,
    )
    .unwrap();
    assert_eq!(options.max_response_bytes, 65_536);
    assert_eq!(options.server_config().max_response_bytes, 65_536);

    // take_auth_guard moves secret out of CommonOptions so no duplicate remains
    options.auth_token = Some("moved-secret".to_owned());
    let guard = options.take_auth_guard();
    assert!(options.auth_token.is_none());
    assert!(guard.is_enabled());
    assert!(guard.verify(Some("moved-secret")));
    assert!(!guard.verify(Some("wrong")));
}

#[test]
fn v090_auth_token_env_trims_surrounding_whitespace() {
    let env = |name: &str| (name == "PADDED_TOKEN").then(|| "  \tmy-secret-value\r\n ".to_owned());
    let mut options = CommonOptions::new("tcp://127.0.0.1:1", &no_env);
    accept_all(&mut options, &["--auth-token-env", "PADDED_TOKEN"], &env).unwrap();
    assert_eq!(options.auth_token.as_deref(), Some("my-secret-value"));
    let guard = options.take_auth_guard();
    assert!(guard.verify(Some("my-secret-value")));
    assert!(!guard.verify(Some("  \tmy-secret-value\r\n ")));
}

#[test]
fn v0160_wave48_max_frame_response_bytes_upper_bound() {
    use crate::server::MAX_ALLOWED_RESPONSE_BYTES;

    let mut options = CommonOptions::new("tcp://127.0.0.1:1", &no_env);
    let too_large = (MAX_ALLOWED_RESPONSE_BYTES + 1).to_string();
    let err = accept_all(
        &mut options,
        &["--max-frame-response-bytes", &too_large],
        &no_env,
    )
    .unwrap_err();
    assert!(
        err.contains(&format!("<= {MAX_ALLOWED_RESPONSE_BYTES}")),
        "{err}"
    );

    let at_ceiling = MAX_ALLOWED_RESPONSE_BYTES.to_string();
    accept_all(
        &mut options,
        &["--max-frame-response-bytes", &at_ceiling],
        &no_env,
    )
    .unwrap();
    assert_eq!(options.max_response_bytes, MAX_ALLOWED_RESPONSE_BYTES);
    assert_eq!(
        options.server_config().max_response_bytes,
        MAX_ALLOWED_RESPONSE_BYTES
    );

    // Direct struct mutation above ceiling is still clamped by server_config().
    options.max_response_bytes = usize::MAX;
    assert_eq!(
        options.server_config().max_response_bytes,
        MAX_ALLOWED_RESPONSE_BYTES
    );
}
