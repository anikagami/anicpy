use std::cell::RefCell;
use std::path::PathBuf;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::{env, fs, process};

use app::models::User;
use app::support::write_transaction;
use laravel::db;
use laravel::task;
use laravel::testing::prelude::*;

struct TempDatabase(PathBuf);

impl Drop for TempDatabase {
    fn drop(&mut self) {
        for suffix in ["", "-wal", "-shm"] {
            let _ = fs::remove_file(format!("{}{suffix}", self.0.display()));
        }
    }
}

thread_local! {
    // Each test runs on its own thread, so the file is removed when the test ends...
    static DATABASE: RefCell<Option<TempDatabase>> = const { RefCell::new(None) };
}

fn application_with_database_file() -> Application {
    static NEXT: AtomicUsize = AtomicUsize::new(0);

    let path = env::temp_dir().join(format!(
        "anicpy-sqlite-{}-{}.sqlite",
        process::id(),
        NEXT.fetch_add(1, Ordering::Relaxed)
    ));
    DATABASE.with(|database| *database.borrow_mut() = Some(TempDatabase(path.clone())));

    app::testing::configure_with_file(&path)
        .with_env("ACCOUNT", "off")
        .create()
}

#[laravel::test(app = application_with_database_file)]
async fn the_database_runs_in_wal_mode_with_foreign_keys(app: Application) -> laravel::Result<()> {
    app.command("migrate").await.assert_successful();

    let journal_mode = db::query!("PRAGMA journal_mode").scalar::<String>().await?;
    let foreign_keys = db::query!("PRAGMA foreign_keys").scalar::<i64>().await?;
    let busy_timeout = db::query!("PRAGMA busy_timeout").scalar::<i64>().await?;
    let synchronous = db::query!("PRAGMA synchronous").scalar::<i64>().await?;

    assert_eq!(journal_mode.as_deref(), Some("wal"));
    assert_eq!(foreign_keys, Some(1));
    assert_eq!(busy_timeout, Some(5_000));
    assert_eq!(synchronous, Some(1));

    Ok(())
}

#[laravel::test(app = application_with_database_file)]
async fn concurrent_writers_and_readers_never_hit_a_locked_database(app: Application) -> laravel::Result<()> {
    const WRITERS: usize = 48;

    app.command("migrate").await.assert_successful();

    let (written, pages) = task::join!(
        task::map(0..WRITERS, 16, async |_| {
            write_transaction(async |_| {
                let before = db::query!("SELECT COUNT(*) FROM users").scalar::<i64>().await?;
                User::factory().create().await?;

                Ok(before)
            })
            .await
        }),
        task::map(0..WRITERS, 8, async |_| {
            app.get("/dashboard").await.assert_ok();
            db::query!("SELECT COUNT(*) FROM users").scalar::<i64>().await
        }),
    );

    assert_eq!(written?.len(), WRITERS);
    assert_eq!(pages?.len(), WRITERS);

    let users = db::query!("SELECT COUNT(*) FROM users").scalar::<i64>().await?;
    assert_eq!(users, Some(WRITERS as i64));

    Ok(())
}
