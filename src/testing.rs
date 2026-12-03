use std::path::Path;

use laravel::Application;
use laravel::foundation::ApplicationBuilder;

/// Create a fresh application for tests, reading `.env.testing` or `.env` with the overrides below.
pub fn create() -> Application {
    configure().create()
}

pub fn configure() -> ApplicationBuilder {
    isolated().refresh_database()
}

/// A fresh application with `ACCOUNT=off`, for tests that request pages without caring about the login.
pub fn create_without_accounts() -> Application {
    configure().with_env("ACCOUNT", "off").create()
}

/// An application on a real database file, without the per-test rollback transaction, so tests can exercise
/// concurrent connections. The caller migrates it and removes the file...
pub fn configure_with_file(path: &Path) -> ApplicationBuilder {
    isolated().with_env("DB_DATABASE", path.display().to_string())
}

fn isolated() -> ApplicationBuilder {
    crate::configure().for_testing(env!("CARGO_MANIFEST_DIR")).with_envs([
        ("APP_ENV", "testing"),
        ("APP_DEBUG", "true"),
        ("APP_NAME", "anicpy"),
        ("APP_URL", "http://localhost:8000"),
        ("BCRYPT_ROUNDS", "4"),
        ("BROADCAST_CONNECTION", "discard"),
        ("CACHE_STORE", "memory"),
        ("DB_CONNECTION", "sqlite"),
        ("FEATURE_STORE", "memory"),
        ("INERTIA_SSR", "false"),
        ("MAIL_MAILER", "log"),
        ("OTEL_SDK_DISABLED", "true"),
        ("QUEUE_CONNECTION", "sync"),
        ("SEARCH_ENGINE", "database"),
        ("SESSION_DRIVER", "memory"),
        ("SMS_SENDER", "log"),
        ("WORKFLOW_STORE", "memory"),
    ])
}
