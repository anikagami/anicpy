use std::time::Duration;

use laravel::config::database::{ConnectionConfig, Database};
use laravel::config::{self, Env};
use laravel::db::sqlx::sqlite::{SqliteConnectOptions, SqliteJournalMode, SqliteSynchronous};

// Web requests plus four queue-worker jobs each hold a connection for a moment, so ten is tight...
const MAX_CONNECTIONS: u32 = 16;

#[config::section]
fn database(env: &Env) -> Database {
    let mut database = Database::from_env(env);

    let path = env
        .get::<String>("DB_DATABASE")
        .unwrap_or_else(|| "storage/app/database.sqlite".into());

    // WAL lets web requests and several backups touch the file at once; `apply_env` would swap these
    // options for a plain `DATABASE_URL`, so it is deliberately not called here...
    let options = SqliteConnectOptions::new()
        .filename(path)
        .create_if_missing(true)
        .journal_mode(SqliteJournalMode::Wal)
        .synchronous(SqliteSynchronous::Normal)
        .busy_timeout(Duration::from_secs(5))
        .foreign_keys(true);

    database.add_connection(
        "sqlite",
        ConnectionConfig::sqlite(options).max_connections(env.get("DB_MAX_CONNECTIONS").unwrap_or(MAX_CONNECTIONS)),
    );

    database
}
