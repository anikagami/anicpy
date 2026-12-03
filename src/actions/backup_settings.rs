//! The Backups settings page: defaults for new accounts, the timezone and Anica reporting. Spec:
//! `docu/functionality/settings.md`.

use laravel::db;

use crate::models::{BackupSettings, Connection};
use crate::services::scheduling::reschedule;
use crate::support::{AccountLabel, ConnectionStatus};

/// The scope an Anica account needs before it can report its backup status.
const STATUS_SCOPE: &str = "anicpy:status";

/// Stores the settings. When the timezone changed, the connected accounts that read their backup time in the
/// administrator's timezone (those with none of their own) get their next backup recalculated; the others are
/// left alone.
pub async fn save(settings: BackupSettings) -> laravel::Result<()> {
    let before = BackupSettings::load().await?.timezone;

    settings.store().await?;

    if before != settings.timezone {
        let followers = Connection::query()
            .filter(Connection::status.eq(ConnectionStatus::Connected))
            .filter(Connection::schedule_timezone.is_null())
            .get()
            .await?;

        for mut connection in followers {
            reschedule(&mut connection).await?;
        }
    }

    Ok(())
}

/// Connected Anica accounts that cannot report yet because they were authorized before the status scope
/// existed. Reading the scopes without the (encrypted) tokens keeps a changed application key from hiding them.
pub async fn accounts_to_reconnect() -> laravel::Result<Vec<AccountLabel>> {
    let rows = db::query!(
        "SELECT connections.id AS id, credentials.scopes AS scopes FROM connections \
         JOIN credentials ON credentials.connection_id = connections.id \
         WHERE connections.provider = 'anica' AND connections.status = 'connected' \
         ORDER BY connections.username"
    )
    .select()
    .await?;

    let mut missing = Vec::new();

    for row in rows {
        let id: i64 = row.try_get("id")?;
        let scopes: Option<String> = row.try_get("scopes")?;
        let granted: Vec<String> = scopes
            .and_then(|scopes| serde_json::from_str(&scopes).ok())
            .unwrap_or_default();

        if !granted.iter().any(|scope| scope == STATUS_SCOPE) {
            missing.extend(Connection::find(id).await?.as_ref().map(AccountLabel::from));
        }
    }

    Ok(missing)
}
