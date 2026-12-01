//! Installs and maintains Coolify on Kubernetes, without Docker.
mod cluster;
mod install;
mod k3s;
mod options;
mod release;
mod restore;
mod system;
mod ui;

use anyhow::{Context, Result, ensure};
use clap::{Parser, Subcommand};
use std::{
    fs,
    io::{IsTerminal, Write},
    os::unix::fs::{DirBuilderExt, MetadataExt, OpenOptionsExt},
    path::PathBuf,
    process::ExitCode,
};
use system::{Cmd, Server, System};

#[derive(Parser)]
#[command(name = "coolifyctl", version = release::VERSION, about = "Installs and maintains Coolify on Kubernetes")]
struct Cli {
    #[command(subcommand)]
    command: Command,
}

#[derive(Subcommand)]
enum Command {
    /// Install, repair or upgrade Coolify on this server
    Install(options::InstallArgs),
    /// Replace the database of Coolify with a backup file
    Restore {
        file: String,
        /// Do not ask
        #[arg(long)]
        yes: bool,
    },
    /// Save the keys that a new server needs to use a backup
    RecoveryKit {
        #[arg(long)]
        output: String,
    },
}

fn main() -> ExitCode {
    match run(Cli::parse().command) {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("\n  ✗ {error:#}");
            ExitCode::FAILURE
        }
    }
}

/// Files that the user names are relative to the current directory.
fn absolute(path: &str) -> Result<String> {
    Ok(std::path::absolute(path)?.to_str().with_context(|| format!("{path} is not a readable name"))?.to_owned())
}

fn run(command: Command) -> Result<()> {
    if let Command::Install(args) = &command
        && args.plan
    {
        // A plan writes no file, so it has no log either.
        let text = install::plan(&Server::default(), &resolved(args)?)?;
        println!("{text}");
        return Ok(());
    }
    let uid = Cmd::new(["id", "-u"]);
    ensure!(Server::default().run(&uid)?.trim() == "0", "Run this as root");
    let date = Server::default().run(&Cmd::new(["date", "+%Y%m%d-%H%M%S"]))?;
    let (name, steps) = match &command {
        Command::Install(_) => ("install", install::STEPS),
        Command::Restore { .. } => ("restore", restore::STEPS),
        Command::RecoveryKit { .. } => ("recovery-kit", 0),
    };
    // One command at a time. The lock ends with this process.
    let lock = lock_file(std::path::Path::new("/run/coolifyctl"))?;
    ensure!(lock.try_lock().is_ok(), "Another coolifyctl command runs on this server");
    let log = PathBuf::from(format!("/var/log/coolify/{name}-{}.log", date.trim()));
    fs::create_dir_all("/var/log/coolify")?;
    let server = Server::new(log.clone())?;
    let mut ui = ui::Ui::new(steps);
    let result = match command {
        Command::Install(args) => {
            ui.print(&format!("\n  {}\n", ui.bold(&format!("Coolify {} on K3s", release::VERSION))));
            install::run(&server, &resolved(&args)?, None, &std::env::current_exe()?, &mut ui)
        }
        Command::Restore { file, yes } => {
            ensure!(yes || confirm()?, "Nothing was changed");
            restore::run(&server, &absolute(&file)?, &mut ui)
        }
        Command::RecoveryKit { output } => {
            install::recovery_kit(&server, &absolute(&output)?).map(|()| ui.print(&format!("  Saved to {output}. Keep it secret and outside this server.")))
        }
    };
    if let Err(error) = &result {
        ui.failed();
        server.log(&format!("{error:#}"));
    }
    result.with_context(|| format!("The log is {}", log.display()))
}

/// The lock is in a directory of root, so no other user can hold it or replace it with a link.
fn lock_file(directory: &std::path::Path) -> Result<fs::File> {
    fs::DirBuilder::new().recursive(true).mode(0o700).create(directory)?;
    let metadata = fs::symlink_metadata(directory)?;
    ensure!(
        metadata.is_dir() && metadata.mode() & 0o077 == 0,
        "{} must be a directory of root only",
        directory.display()
    );
    Ok(fs::OpenOptions::new().create(true).truncate(false).write(true).mode(0o600).open(directory.join("lock"))?)
}

fn resolved(args: &options::InstallArgs) -> Result<options::InstallArgs> {
    let mut args = args.clone();
    args.extra_ca = args.extra_ca.as_deref().map(absolute).transpose()?;
    args.recovery_kit = args.recovery_kit.as_deref().map(absolute).transpose()?;
    Ok(args)
}

fn confirm() -> Result<bool> {
    ensure!(std::io::stdin().is_terminal(), "Add --yes to replace the database without a question");
    print!("  Coolify stops and its database is replaced. Continue? [y/N] ");
    std::io::stdout().flush()?;
    let mut answer = String::new();
    std::io::stdin().read_line(&mut answer)?;
    Ok(answer.trim().eq_ignore_ascii_case("y"))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_one_command_runs_and_the_lock_is_private() {
        let directory = tempfile::tempdir().unwrap();
        let path = directory.path().join("lock");
        let first = lock_file(&path).unwrap();
        first.try_lock().unwrap();
        assert!(lock_file(&path).unwrap().try_lock().is_err());
        fs::set_permissions(&path, std::os::unix::fs::PermissionsExt::from_mode(0o777)).unwrap();
        assert!(lock_file(&path).is_err());
    }

    #[test]
    fn the_command_line_is_valid() {
        use clap::CommandFactory;
        Cli::command().debug_assert();
    }

    #[test]
    fn options_of_later_versions_are_refused() {
        for option in ["--attach", "--menu", "--config=x", "--join=x", "--set=a=b"] {
            assert!(Cli::try_parse_from(["coolifyctl", "install", option]).is_err(), "{option}");
        }
        assert!(Cli::try_parse_from(["coolifyctl", "install", "--preview", "--nightly"]).is_err());
        assert!(Cli::try_parse_from(["coolifyctl", "install", "5.0.0", "--runtime", "k3s", "--domain", "c.test", "--plan"]).is_ok());
    }
}
