fn main() {
    println!("cargo::rerun-if-env-changed=CARGO_CFG_TARGET_OS");
    println!("cargo::rerun-if-env-changed=PHP");
    println!("cargo::rerun-if-env-changed=PHP_CONFIG");

    if std::env::var("CARGO_CFG_TARGET_OS").as_deref() == Ok("macos") {
        // PHP loads the extension into the host PHP binary where Zend engine symbols reside.
        println!("cargo::rustc-cdylib-link-arg=-undefined");
        println!("cargo::rustc-cdylib-link-arg=dynamic_lookup");
    }
}
