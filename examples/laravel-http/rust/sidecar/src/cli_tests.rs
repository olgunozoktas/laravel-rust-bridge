use bridge_laravel_http::DEFAULT_MAX_RESPONSE_BODY_BYTES;

use super::{Command, parse_args};

fn strings(values: &[&str]) -> Vec<String> {
    values.iter().map(|v| (*v).to_owned()).collect()
}

fn no_env(_: &str) -> Option<String> {
    None
}

#[test]
fn no_arguments_give_the_documented_defaults() {
    let Ok(Command::Run(config)) = parse_args(Vec::new(), &no_env) else {
        panic!("expected Run");
    };
    assert_eq!(config.common.listen, "tcp://127.0.0.1:7878");
    assert_eq!(config.common.worker_threads, 2);
    assert_eq!(config.timeout_ms, 30_000);
    assert_eq!(config.connect_timeout_ms, 10_000);
    assert!(config.user_agent.starts_with("LaravelRustBridge/"));
    assert!(!config.block_private_networks);
    assert!(config.allowed_hosts.is_empty());
    assert_eq!(
        config.max_response_body_bytes,
        DEFAULT_MAX_RESPONSE_BODY_BYTES
    );
}

#[test]
fn http_flags_and_shared_flags_are_read_in_any_order() {
    let env = |name: &str| (name == "TOKEN").then(|| "abc".to_owned());
    let Ok(Command::Run(config)) = parse_args(
        strings(&[
            "--timeout-ms",
            "1500",
            "--worker-threads",
            "4",
            "--connect-timeout-ms",
            "700",
            "--user-agent",
            "Probe/1",
            "--auth-token-env",
            "TOKEN",
            "--block-private-networks",
            "--allowed-hosts",
            " api.example.com, ,*.trusted.test ",
            "--max-response-bytes",
            "4096",
            "--listen",
            "unix:///h.sock",
        ]),
        &env,
    ) else {
        panic!("expected Run");
    };
    assert_eq!(config.timeout_ms, 1_500);
    assert_eq!(config.connect_timeout_ms, 700);
    assert_eq!(config.user_agent, "Probe/1");
    assert!(config.block_private_networks);
    assert_eq!(
        config.allowed_hosts,
        vec!["api.example.com", "*.trusted.test"]
    );
    assert_eq!(config.max_response_body_bytes, 4_096);
    assert_eq!(config.common.worker_threads, 4);
    assert_eq!(config.common.listen, "unix:///h.sock");
    assert_eq!(config.common.auth_token.as_deref(), Some("abc"));
}

#[test]
fn bad_values_unknown_flags_and_help() {
    assert_eq!(parse_args(strings(&["-h"]), &no_env), Ok(Command::Help));
    assert_eq!(
        parse_args(strings(&["--timeout-ms", "slow"]), &no_env),
        Err("invalid --timeout-ms value: slow".to_owned())
    );
    assert_eq!(
        parse_args(strings(&["--max-response-bytes"]), &no_env),
        Err("--max-response-bytes requires a byte count".to_owned())
    );
    assert_eq!(
        parse_args(strings(&["--user-agent"]), &no_env),
        Err("--user-agent requires a value".to_owned())
    );
    assert_eq!(
        parse_args(strings(&["--verbose"]), &no_env),
        Err("unknown argument: --verbose".to_owned())
    );
}

#[test]
fn debug_output_redacts_the_token() {
    let env = |_: &str| Some("top-secret-token".to_owned());
    let Ok(Command::Run(config)) = parse_args(strings(&["--auth-token-env", "T"]), &env) else {
        panic!("expected Run");
    };
    let rendered = format!("{config:?}");
    assert!(!rendered.contains("top-secret-token"), "{rendered}");
    assert!(rendered.contains("[REDACTED]"));
}

#[test]
fn max_total_response_bytes_defaults_to_256_mib_and_is_read() {
    let Ok(Command::Run(config)) = parse_args(Vec::new(), &no_env) else {
        panic!("expected Run");
    };
    assert_eq!(config.max_total_response_bytes, 256 * 1024 * 1024);

    let Ok(Command::Run(config)) =
        parse_args(strings(&["--max-total-response-bytes", "65536"]), &no_env)
    else {
        panic!("expected Run");
    };
    assert_eq!(config.max_total_response_bytes, 65_536);
}

#[test]
fn max_total_response_bytes_zero_bad_or_missing_is_refused() {
    for raw in ["0", "-1", "lots"] {
        assert_eq!(
            parse_args(strings(&["--max-total-response-bytes", raw]), &no_env),
            Err(format!(
                "invalid --max-total-response-bytes value: {raw} (expected a byte count above 0)"
            ))
        );
    }
    assert_eq!(
        parse_args(strings(&["--max-total-response-bytes"]), &no_env),
        Err("--max-total-response-bytes requires a byte count".to_owned())
    );
}

#[test]
fn allowed_hosts_with_zero_valid_patterns_fails_closed() {
    for raw in ["", " , , "] {
        assert_eq!(
            parse_args(strings(&["--allowed-hosts", raw]), &no_env),
            Err("--allowed-hosts must contain at least one valid host pattern".to_owned()),
            "expected fail-closed rejection for --allowed-hosts={raw:?}"
        );
    }

    // P1-15: Any invalid pattern in --allowed-hosts must fail fast (never silently dropped).
    for (raw, bad_entry) in [
        ("*., .", "*."),
        ("*", "*"),
        ("api.example.com, *.", "*."),
        ("api.example.com, bad*host", "bad*host"),
        ("https://api.example.com", "https://api.example.com"),
    ] {
        assert_eq!(
            parse_args(strings(&["--allowed-hosts", raw]), &no_env),
            Err(format!(
                "invalid host pattern in --allowed-hosts: `{bad_entry}`"
            )),
            "expected fail-fast rejection for --allowed-hosts={raw:?}"
        );
    }
}

#[test]
fn v070_validates_timeout_ms_and_connect_timeout_ms_ranges() {
    let too_high = (bridge_laravel_http::MAX_ITEM_TIMEOUT_MS + 1).to_string();
    for flag in ["--timeout-ms", "--connect-timeout-ms"] {
        for bad in ["0", too_high.as_str()] {
            let err = parse_args(strings(&[flag, bad]), &no_env).unwrap_err();
            assert!(
                err.contains("expected 1 to"),
                "expected range error for {flag} {bad}, got: {err}"
            );
        }
        let max_ok = bridge_laravel_http::MAX_ITEM_TIMEOUT_MS.to_string();
        assert!(parse_args(strings(&[flag, "1"]), &no_env).is_ok());
        assert!(parse_args(strings(&[flag, &max_ok]), &no_env).is_ok());
    }
}

#[test]
fn v0140_validates_user_agent_zero_response_bytes_and_policy_flags() {
    // Reject CR/LF/NUL and invalid HTTP header value bytes in --user-agent.
    for bad_ua in [
        "Bad\r\nX-Injected: 1",
        "Bad\nAgent",
        "Bad\rAgent",
        "Bad\0Agent",
        "Bad\x7fAgent",
    ] {
        let err = parse_args(strings(&["--user-agent", bad_ua]), &no_env)
            .expect_err("invalid --user-agent must fail");
        assert!(
            err.contains("invalid --user-agent value"),
            "unexpected error for {bad_ua:?}: {err}"
        );
    }

    // Reject --max-response-bytes 0 and non-numeric values.
    for bad_bytes in ["0", "-1", "abc"] {
        let err = parse_args(strings(&["--max-response-bytes", bad_bytes]), &no_env)
            .expect_err("invalid --max-response-bytes must fail");
        assert!(
            err.contains("expected a byte count above 0"),
            "unexpected error for {bad_bytes}: {err}"
        );
    }

    // Reject leading dot and empty DNS labels in --allowed-hosts.
    for bad_host in [".example.com", "*..example.com", "api..example.com"] {
        let err = parse_args(strings(&["--allowed-hosts", bad_host]), &no_env)
            .expect_err("invalid --allowed-hosts pattern must fail");
        assert!(
            err.contains("invalid host pattern"),
            "unexpected error for {bad_host}: {err}"
        );
    }

    // Validate --max-batch-timeout-ms and --max-response-headers-bytes.
    let too_high_batch = (bridge_laravel_http::MAX_BATCH_TIMEOUT_MS + 1).to_string();
    for bad in ["0", too_high_batch.as_str(), "nope"] {
        assert!(parse_args(strings(&["--max-batch-timeout-ms", bad]), &no_env).is_err());
    }
    for bad in ["0", "-5", "nope"] {
        assert!(parse_args(strings(&["--max-response-headers-bytes", bad]), &no_env).is_err());
    }

    let Ok(Command::Run(config)) = parse_args(
        strings(&[
            "--max-batch-timeout-ms",
            "45000",
            "--max-response-headers-bytes",
            "16384",
        ]),
        &no_env,
    ) else {
        panic!("expected Run");
    };
    assert_eq!(config.max_batch_timeout_ms, 45_000);
    assert_eq!(config.max_response_headers_bytes, 16_384);
}
