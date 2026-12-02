//! Puts the Helm chart into the binary, so one verified file installs one version.
use std::{env, fs, path::Path};

fn main() {
    let chart = Path::new(&env::var("CARGO_MANIFEST_DIR").unwrap()).join("../chart/coolify");
    let mut files = Vec::new();
    collect(&chart, &chart, &mut files);
    files.sort();
    let mut code = String::from("pub const CHART: &[(&str, &str)] = &[\n");
    for (name, path) in files {
        code += &format!("    ({name:?}, include_str!({path:?})),\n");
    }
    fs::write(Path::new(&env::var("OUT_DIR").unwrap()).join("chart.rs"), code + "];\n").unwrap();
    println!("cargo:rerun-if-changed={}", chart.display());
    for name in ["COOLIFY_VERSION", "COOLIFY_IMAGE", "COOLIFY_CHART", "COOLIFY_CDN"] {
        println!("cargo:rerun-if-env-changed={name}");
    }
}

fn collect(root: &Path, directory: &Path, files: &mut Vec<(String, String)>) {
    for entry in fs::read_dir(directory).unwrap() {
        let path = entry.unwrap().path();
        if path.is_dir() {
            collect(root, &path, files);
        } else {
            let name = path.strip_prefix(root).unwrap().to_str().unwrap().replace('\\', "/");
            files.push((name, path.canonicalize().unwrap().to_str().unwrap().to_owned()));
        }
    }
}
