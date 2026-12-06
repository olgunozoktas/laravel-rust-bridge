//! Unit tests of the shared response byte budget.

use super::*;

#[test]
fn a_reservation_takes_bytes_up_to_the_limit_and_no_more() {
    let budget = ByteBudget::new(100);
    let mut first = budget.reservation();
    assert!(first.grow(60));
    assert!(first.grow(40));
    assert_eq!(budget.used(), 100);

    let mut second = budget.reservation();
    assert!(!second.grow(1));
    assert_eq!(budget.used(), 100, "a refused grow takes nothing");
}

#[test]
fn dropping_a_reservation_gives_its_bytes_back() {
    let budget = ByteBudget::new(100);
    let mut first = budget.reservation();
    assert!(first.grow(70));
    let mut second = budget.reservation();
    assert!(!second.grow(40));

    drop(first);
    assert_eq!(budget.used(), 0);
    assert!(second.grow(40));
    assert_eq!(budget.used(), 40);
}

#[test]
fn a_response_hold_keeps_every_reservation_until_it_is_dropped() {
    let budget = ByteBudget::new(100);
    let mut a = budget.reservation();
    let mut b = budget.reservation();
    assert!(a.grow(30));
    assert!(b.grow(20));

    let hold = ResponseHold(vec![a, b]);
    assert_eq!(budget.used(), 50);
    drop(hold);
    assert_eq!(budget.used(), 0);
}

#[test]
fn a_grow_that_would_overflow_is_refused() {
    let budget = ByteBudget::new(usize::MAX);
    let mut first = budget.reservation();
    assert!(first.grow(usize::MAX - 1));
    let mut second = budget.reservation();
    assert!(!second.grow(2));
    assert_eq!(budget.used(), usize::MAX - 1);
}

#[test]
fn json_text_len_matches_what_serde_json_writes() {
    let every_ascii: String = (0u8..=0x7f).map(char::from).collect();
    for text in [
        "",
        "plain",
        "quote \" and back\\slash",
        "line\nbreak\ttab\r\u{8}\u{c}",
        "\u{0}\u{1}\u{1f}\u{7f}",
        "é ü 漢字 🦀",
        "\u{fffd}",
        every_ascii.as_str(),
    ] {
        let written = serde_json::to_string(text).expect("serialize");
        assert_eq!(json_text_len(text), written.len(), "{written}");
    }
}
