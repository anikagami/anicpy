//! The optional note to Anica that a backup worked or failed. Spec: `docu/functionality/anica-status-reporting.md`.

use std::time::Duration;

use laravel::http::client;
use laravel::time::ToSpan;
use serde_json::json;

use super::credentials::ProviderCredentials;
use super::http::retry_after;
use crate::config::anicpy::Anicpy;
use crate::support::{BackupSchedule, ProviderError};

pub const SCOPE: &str = "anicpy:status";

const LONGEST_WAIT: Duration = Duration::from_secs(900);

/// How Anica answered, reduced to what the job does next.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum StatusReport {
    Accepted,
    /// A 4xx that a retry cannot change; holds the status code.
    Rejected(u16),
    /// A 429, 5xx or lost connection; holds the wait Anica asked for, clamped to 1…900 seconds.
    Delayed(Option<Duration>),
}

/// Whether the account was authorized with the scope the endpoint needs (older ones were not).
pub fn may_report(credentials: &ProviderCredentials) -> bool {
    credentials.scopes.iter().any(|scope| scope == SCOPE)
}

/// One attempt, never retried here. The token goes only to the configured API origin and is never logged.
pub async fn report_status(
    credentials: &ProviderCredentials,
    succeeded: bool,
    schedule: BackupSchedule,
) -> Result<StatusReport, ProviderError> {
    let base = laravel::config()
        .section::<Anicpy>()
        .anica_api_url()
        .map_err(ProviderError::message)?;

    let body = json!({
        "status": if succeeded { "success" } else { "failed" },
        "interval": interval(schedule),
    });

    let answer = client::post(format!("{base}/anicpy/status"))
        .accept_json()
        .token(&credentials.token)
        .json(body)
        .timeout(15.seconds())
        .await;

    let Ok(response) = answer else {
        return Ok(StatusReport::Delayed(None));
    };

    Ok(match response.status().as_u16() {
        200..=299 => StatusReport::Accepted,
        429 => StatusReport::Delayed(retry_after(&response).map(clamp)),
        500.. => StatusReport::Delayed(None),
        status => StatusReport::Rejected(status),
    })
}

fn clamp(wait: Duration) -> Duration {
    wait.clamp(Duration::from_secs(1), LONGEST_WAIT)
}

const fn interval(schedule: BackupSchedule) -> &'static str {
    match schedule {
        BackupSchedule::Manual => "manual",
        BackupSchedule::Weekly => "weekly",
        BackupSchedule::EveryTwoWeeks => "biweekly",
        BackupSchedule::Monthly => "monthly",
    }
}
