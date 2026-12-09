//! 动态链接官方的 libduckdb.so 时，让程序先在自己所在的目录里找它，
//! 这样把两个文件放在一起就能跑，不用装到系统目录。
fn main() {
    println!("cargo:rerun-if-changed=build.rs");
    if std::env::var_os("CARGO_FEATURE_BUNDLED").is_none()
        && std::env::var("CARGO_CFG_TARGET_OS").is_ok_and(|os| os == "linux")
    {
        println!("cargo:rustc-link-arg-bins=-Wl,-rpath,$ORIGIN");
    }
}
