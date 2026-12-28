//! Unit tests of `ReplyHold`: a module's hold lives until the server has written the reply, and a module without a
//! hold works as before.

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::Duration;

use serde_json::{Value, json};
use tokio::io::{AsyncBufReadExt, AsyncWriteExt, BufReader};

use super::connection::handle_connection;
use crate::auth::AuthGuard;
use crate::module::{HeldModuleFuture, ModuleFuture, ReplyHold, SidecarModule};
use crate::protocol::ModuleRegistry;

/// Sets its flag when it is dropped.
struct DropFlag(Arc<AtomicBool>);

impl Drop for DropFlag {
    fn drop(&mut self) {
        self.0.store(true, Ordering::SeqCst);
    }
}

/// `big` returns a 64 KiB string and a hold that sets `dropped`.
struct HoldingModule {
    dropped: Arc<AtomicBool>,
}

impl SidecarModule for HoldingModule {
    fn name(&self) -> &'static str {
        "holding"
    }

    fn actions(&self) -> &'static [&'static str] {
        &["big"]
    }

    fn handle<'a>(&'a self, _action: &'a str, _payload: Value) -> ModuleFuture<'a> {
        Box::pin(async { Ok(Value::Null) })
    }

    fn handle_held<'a>(&'a self, _action: &'a str, _payload: Value) -> HeldModuleFuture<'a> {
        let hold = ReplyHold::new(DropFlag(Arc::clone(&self.dropped)));
        Box::pin(async move { (Ok(json!("x".repeat(64 * 1024))), Some(hold)) })
    }
}

/// Only `handle`: the default `handle_held` must return its result and no hold.
struct PlainModule;

impl SidecarModule for PlainModule {
    fn name(&self) -> &'static str {
        "plain"
    }

    fn actions(&self) -> &'static [&'static str] {
        &["echo"]
    }

    fn handle<'a>(&'a self, _action: &'a str, payload: Value) -> ModuleFuture<'a> {
        Box::pin(async move { Ok(payload) })
    }
}

fn registry(dropped: &Arc<AtomicBool>) -> Arc<ModuleRegistry> {
    Arc::new(
        ModuleRegistry::new(AuthGuard::disabled(), json!({}))
            .register(HoldingModule {
                dropped: Arc::clone(dropped),
            })
            .register(PlainModule),
    )
}

#[tokio::test]
async fn the_hold_lives_until_the_reply_is_written() {
    let dropped = Arc::new(AtomicBool::new(false));
    // A 256-byte pipe: the server's write of the 64 KiB reply waits until the client reads.
    let (client, server) = tokio::io::duplex(256);
    let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection(
        server,
        registry(&dropped),
        Duration::from_secs(5),
        shutdown_rx,
    ));
    let mut client = BufReader::new(client);
    client
        .get_mut()
        .write_all(b"{\"id\":\"h\",\"module\":\"holding\",\"action\":\"big\"}\n")
        .await
        .unwrap();

    tokio::time::sleep(Duration::from_millis(200)).await;
    assert!(
        !dropped.load(Ordering::SeqCst),
        "the hold was dropped before the reply was written"
    );

    let mut reply = String::new();
    client.read_line(&mut reply).await.unwrap();
    assert!(
        reply.starts_with("{\"id\":\"h\",\"ok\":true"),
        "{reply:.80}"
    );
    assert!(reply.len() > 64 * 1024);

    for _ in 0..100 {
        if dropped.load(Ordering::SeqCst) {
            break;
        }
        tokio::time::sleep(Duration::from_millis(10)).await;
    }
    assert!(
        dropped.load(Ordering::SeqCst),
        "the hold was not dropped after the write"
    );

    client.get_mut().shutdown().await.unwrap();
    task.await.unwrap().unwrap();
}

#[tokio::test]
async fn dispatch_frame_returns_the_result_and_drops_the_hold() {
    let dropped = Arc::new(AtomicBool::new(false));
    let registry = registry(&dropped);

    let response = registry
        .dispatch_frame("{\"id\":\"h\",\"module\":\"holding\",\"action\":\"big\"}")
        .await
        .unwrap();
    assert!(response.ok);
    assert!(dropped.load(Ordering::SeqCst));
}

#[tokio::test]
async fn a_module_without_a_hold_returns_its_result_and_no_hold() {
    let dropped = Arc::new(AtomicBool::new(false));
    let (response, hold) = registry(&dropped)
        .dispatch_frame_held(
            "{\"id\":\"p\",\"module\":\"plain\",\"action\":\"echo\",\"payload\":{\"n\":3}}",
        )
        .await
        .unwrap();
    assert!(hold.is_none());
    assert_eq!(response.result, Some(json!({"n": 3})));

    let (_, hold) = registry(&dropped)
        .dispatch_frame_held("{\"id\":\"q\",\"module\":\"ghost\",\"action\":\"x\"}")
        .await
        .unwrap();
    assert!(hold.is_none());
}
