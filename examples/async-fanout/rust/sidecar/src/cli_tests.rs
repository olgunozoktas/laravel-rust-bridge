use super::{Command, parse_args};

fn strings(values: &[&str]) -> Vec<String> {
    values.iter().map(|v| (*v).to_owned()).collect()
}

fn no_env(_: &str) -> Option<String> {
    None
}

#[test]
fn no_arguments_run_on_port_7879_with_two_workers() {
    let Ok(Command::Run(options)) = parse_args(Vec::new(), &no_env) else {
        panic!("expected Run");
    };
    assert_eq!(options.listen, "tcp://127.0.0.1:7879");
    assert_eq!(options.worker_threads, 2);
    assert_eq!(options.auth_token, None);
}

#[test]
fn shared_flags_are_read() {
    let env = |name: &str| (name == "TOKEN").then(|| "abc".to_owned());
    let Ok(Command::Run(options)) = parse_args(
        strings(&[
            "--listen",
            "unix:///s.sock",
            "--auth-token-env",
            "TOKEN",
            "--worker-threads",
            "5",
            "--max-connections",
            "9",
        ]),
        &env,
    ) else {
        panic!("expected Run");
    };
    assert_eq!(options.listen, "unix:///s.sock");
    assert_eq!(options.auth_token.as_deref(), Some("abc"));
    assert_eq!(options.worker_threads, 5);
    assert_eq!(options.max_connections, 9);
}

#[test]
fn help_wins_and_an_unknown_or_http_only_flag_is_refused() {
    assert_eq!(parse_args(strings(&["--help"]), &no_env), Ok(Command::Help));
    assert_eq!(
        parse_args(strings(&["--worker-threads", "2", "-h"]), &no_env),
        Ok(Command::Help)
    );
    assert_eq!(
        parse_args(strings(&["--timeout-ms", "5"]), &no_env),
        Err("unknown argument: --timeout-ms".to_owned())
    );
    assert_eq!(
        parse_args(strings(&["--worker-threads", "0"]), &no_env),
        Err("invalid --worker-threads value: 0 (expected 1 to 1024)".to_owned())
    );
}
