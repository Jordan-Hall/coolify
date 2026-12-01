//! The step list of install.sh: the terminal shows the steps, the log has everything else.
use std::{
    io::{IsTerminal, Write},
    sync::{
        Arc,
        atomic::{AtomicBool, Ordering},
    },
    thread,
    time::{Duration, Instant},
};

pub struct Ui {
    tty: bool,
    color: bool,
    total: usize,
    number: usize,
    started: Instant,
    step: Option<Step>,
    warnings: Vec<String>,
}

struct Step {
    title: String,
    started: Instant,
    spinner: Option<(Arc<AtomicBool>, thread::JoinHandle<()>)>,
}

pub fn duration(time: Duration) -> String {
    let ms = time.as_millis();
    if ms < 60_000 {
        format!("{}.{}s", ms / 1000, ms % 1000 / 100)
    } else {
        format!("{}m {}s", ms / 60_000, ms % 60_000 / 1000)
    }
}

/// One line of 80 columns. The result sign follows it.
pub fn line(number: usize, total: usize, title: &str, right: &str) -> String {
    let left = format!("  {:<5}{title}", format!("{number}/{total}"));
    let pad = 80usize.saturating_sub(left.chars().count() + right.chars().count() + 2).max(2);
    format!("{left}{}{right} ", " ".repeat(pad))
}

impl Ui {
    pub fn new(total: usize) -> Self {
        let tty = std::io::stdout().is_terminal() && std::env::var("TERM").is_ok_and(|term| term != "dumb");
        Self {
            tty,
            color: tty && std::env::var_os("NO_COLOR").is_none(),
            total,
            number: 0,
            started: Instant::now(),
            step: None,
            warnings: Vec::new(),
        }
    }

    fn paint(&self, code: &str, text: &str) -> String {
        if self.color { format!("\x1b[{code}m{text}\x1b[0m") } else { text.to_owned() }
    }

    pub fn print(&self, text: &str) {
        let mut out = std::io::stdout().lock();
        let _ = writeln!(out, "{text}");
        let _ = out.flush();
    }

    pub fn bold(&self, text: &str) -> String {
        self.paint("1", text)
    }

    pub fn start(&mut self, title: &str) {
        self.number += 1;
        let spinner = self.tty.then(|| {
            let (stop, text) = (Arc::new(AtomicBool::new(false)), line(self.number, self.total, title, ""));
            let flag = Arc::clone(&stop);
            let handle = thread::spawn(move || {
                for frame in ["◜", "◠", "◝", "◞", "◡", "◟"].iter().cycle() {
                    if flag.load(Ordering::Relaxed) {
                        break;
                    }
                    print!("\r\x1b[2K{text}{frame}");
                    let _ = std::io::stdout().flush();
                    thread::sleep(Duration::from_millis(120));
                }
                print!("\r\x1b[2K");
            });
            (stop, handle)
        });
        self.step = Some(Step {
            title: title.to_owned(),
            started: Instant::now(),
            spinner,
        });
    }

    fn end(&mut self, sign: &str, code: &str) {
        if let Some(step) = self.step.take() {
            if let Some((stop, handle)) = step.spinner {
                stop.store(true, Ordering::Relaxed);
                let _ = handle.join();
            }
            let text = line(self.number, self.total, &step.title, &duration(step.started.elapsed()));
            self.print(&format!("{text}{}", self.paint(code, sign)));
        }
        for warning in std::mem::take(&mut self.warnings) {
            self.print(&self.paint("33", &format!("       ! {warning}")));
        }
    }

    pub fn done(&mut self) {
        self.end("✓", "32");
    }

    pub fn failed(&mut self) {
        self.end("✗", "31");
    }

    pub fn warn(&mut self, text: impl Into<String>) {
        self.warnings.push(text.into());
        if self.step.is_none() {
            self.done();
        }
    }

    pub fn elapsed(&self) -> String {
        duration(self.started.elapsed())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_line_has_the_same_width_for_every_step() {
        for (number, title, right) in [(1, "Checking the server", "0.4s"), (9, "Finishing", "12m 10s")] {
            assert_eq!(line(number, 9, title, right).chars().count(), 79);
        }
        assert!(line(1, 9, &"x".repeat(200), "1s").ends_with("x  1s "));
    }

    #[test]
    fn times_are_short() {
        assert_eq!(duration(Duration::from_millis(1450)), "1.4s");
        assert_eq!(duration(Duration::from_secs(75)), "1m 15s");
    }
}
