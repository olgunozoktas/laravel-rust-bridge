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

#[test]
fn v070_utf8_lossy_metrics_matches_from_utf8_lossy_and_serde_json_in_one_pass() {
    let samples: [&[u8]; 4] = [
        b"hello \"world\"\n\t\x01",
        &[0xff, 0xfe, b'"', b'\\', 0x80, 0x00, b'a'],
        &[0xc3, 0x28, 0xe2, 0x28, 0xa1, 0xf0, 0x28, 0x8c, 0xbc],
        &[0xff; 64],
    ];
    for bytes in samples {
        let lossy = String::from_utf8_lossy(bytes);
        let serialized = serde_json::to_string(lossy.as_ref()).expect("serialize");
        let metrics = utf8_lossy_metrics(bytes);
        assert_eq!(metrics.lossy_len, lossy.len());
        assert_eq!(metrics.json_text_len, serialized.len());
    }
}

#[test]
fn v080_swar_json_text_len_matches_serde_across_all_byte_lanes() {
    // Test every ASCII byte (0x00..=0x7F) placed at every lane offset (0..8) inside an 8-byte word
    // plus unaligned tail lengths (1..16) and large printable-ASCII payloads.
    for byte in 0u8..=0x7fu8 {
        for lane in 0..8 {
            let mut buf = [b'A'; 16];
            buf[lane] = byte;
            let text = std::str::from_utf8(&buf).expect("valid ASCII");
            let expected = serde_json::to_string(text).expect("serialize").len();
            assert_eq!(
                json_text_len(text),
                expected,
                "mismatch for byte 0x{byte:02x} at lane {lane}"
            );
        }
    }

    // Pure printable ASCII (fast path) and mixed UTF-8 across every alignment offset.
    let pure_ascii = "abcdefgh01234567!#$%&'()*+,-./:;<=>?@[]^_`{|}~ ".repeat(128);
    assert_eq!(
        json_text_len(&pure_ascii),
        serde_json::to_string(&pure_ascii).unwrap().len()
    );
    for prefix_len in 0..16 {
        let s = format!("{}{}", "x".repeat(prefix_len), "€🦀é\"\\\x07\n");
        assert_eq!(json_text_len(&s), serde_json::to_string(&s).unwrap().len());
    }
}

#[test]
fn v090_swar_word_scan_exact_across_all_bytes_and_keeps_utf8_fast_path() {
    // Prove exact equivalence across EVERY byte value 0x00..=0xFF in EVERY lane (0..8)
    // surrounded by printable ASCII, high-bit UTF-8 continuation/leading bytes, and boundary values.
    for filler in [b'A', 0x20, 0x21, 0x7f, 0x80, 0xc3, 0xe2, 0xf0, 0xff] {
        for byte in 0u8..=0xffu8 {
            for lane in 0..8 {
                let mut chunk = [filler; 8];
                chunk[lane] = byte;
                let word = u64::from_ne_bytes(chunk);
                let expected = chunk.iter().any(|&b| json_escape_extra(b) > 0);
                assert_eq!(
                    word_needs_json_escape_scan(word),
                    expected,
                    "SWAR mismatch for byte 0x{byte:02x} at lane {lane} with filler 0x{filler:02x}"
                );
            }
        }
    }

    // Multibyte UTF-8 strings (Turkish, Euro, CJK, emoji) MUST stay on the 8-byte SWAR fast path.
    for utf8_text in ["ğüşöçıİĞÜŞÖÇ", "€€€€€€€€", "🦀🦀🦀🦀", "日本語テキストUTF8"]
    {
        let (chunks, _) = utf8_text.as_bytes().as_chunks::<8>();
        assert!(!chunks.is_empty());
        for chunk in chunks {
            assert!(
                !word_needs_json_escape_scan(u64::from_ne_bytes(*chunk)),
                "pure multibyte UTF-8 chunk {chunk:?} should stay on SWAR fast path"
            );
        }
        assert_eq!(
            json_text_len(utf8_text),
            serde_json::to_string(utf8_text).unwrap().len()
        );
    }
}
