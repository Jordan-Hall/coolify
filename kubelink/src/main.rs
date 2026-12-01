//! Connects Coolify to Kubernetes clusters. It keeps credentials in memory only and stores nothing.

mod api;
mod cluster;
mod credential;
mod discovery;
mod error;
mod helm;
mod network;
mod object;
mod session;
mod store;
mod stream;
mod watch;

use std::process::ExitCode;
use std::sync::Arc;

/// Reads the token from the variable, or from the file that another variable names.
fn token(value: Option<String>, file: Option<String>) -> Result<String, String> {
    let text = match (value, file) {
        (Some(value), _) if !value.trim().is_empty() => value,
        (_, Some(file)) => std::fs::read_to_string(&file).map_err(|e| format!("{file}: {e}"))?,
        _ => return Err("Set KUBELINK_TOKEN or KUBELINK_TOKEN_FILE.".into()),
    };
    let text = text.trim();
    if text.len() < 32 {
        return Err("The token must have at least 32 characters.".into());
    }
    Ok(text.to_owned())
}

async fn serve() -> Result<(), String> {
    let set = |name| std::env::var(name).ok();
    let token = token(set("KUBELINK_TOKEN"), set("KUBELINK_TOKEN_FILE"))?;
    let address = set("KUBELINK_LISTEN").unwrap_or_else(|| "127.0.0.1:7090".into());
    rustls::crypto::ring::default_provider()
        .install_default()
        .map_err(|_| "TLS is already set up.")?;
    let app = Arc::new(api::App::new(token, stream::Limits::default()));
    let listener = tokio::net::TcpListener::bind(&address)
        .await
        .map_err(|e| format!("{address}: {e}"))?;
    println!("kubelink listens on {address}");
    tokio::select! {
        end = async { axum::serve(listener, api::router(app)).await } => end.map_err(|e| e.to_string()),
        () = stopped() => Ok(()),
    }
}

async fn stopped() {
    let interrupt = tokio::signal::ctrl_c();
    #[cfg(unix)]
    if let Ok(mut terminate) =
        tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate())
    {
        tokio::select! {
            _ = terminate.recv() => {}
            _ = interrupt => {}
        }
        return;
    }
    let _ = interrupt.await;
}

#[tokio::main]
async fn main() -> ExitCode {
    match serve().await {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("kubelink: {error}");
            ExitCode::FAILURE
        }
    }
}

#[cfg(test)]
mod tests {
    use super::token;

    #[test]
    fn needs_a_long_token() {
        let long = "x".repeat(32);
        assert_eq!(token(Some(format!(" {long}\n")), None), Ok(long));
        for short in [
            None,
            Some(String::new()),
            Some(" ".repeat(40)),
            Some("x".repeat(31)),
        ] {
            assert!(token(short, None).is_err());
        }
    }

    #[test]
    fn reads_the_token_from_a_file() {
        let path = std::env::temp_dir().join(format!("kubelink-{}", std::process::id()));
        std::fs::write(&path, format!("{}\n", "y".repeat(40))).unwrap();
        let file = || Some(path.display().to_string());
        assert_eq!(token(None, file()), Ok("y".repeat(40)));
        assert_eq!(token(Some(String::new()), file()), Ok("y".repeat(40)));
        std::fs::remove_file(&path).unwrap();
        assert!(token(None, file()).is_err());
    }
}
