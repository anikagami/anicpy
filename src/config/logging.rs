use laravel::config::logging::{LogChannel, LogFormat, Logging};
use laravel::config::{self, Env};

/// Standard error stays readable text at the level of `LOG_LEVEL`. The daily file is JSON, which the Logs page
/// parses into entries, and keeps only warnings and errors so the routine request lines don't fill the disk.
#[config::section]
fn logging(env: &Env) -> Logging {
    Logging {
        channels: vec![
            LogChannel::stderr(),
            LogChannel::daily().level("warn").format(LogFormat::Json),
        ],
        ..Logging::from_env(env)
    }
}
