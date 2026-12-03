use laravel::storage;
use laravel::stream::TryStreamExt;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use serde_json::{Value, json};

const TODAY: &str = "laravel.2026-12-03.log";
const YESTERDAY: &str = "laravel.2026-12-02.log";

fn today() -> Timestamp {
    "2026-12-03T10:00:00Z".parse().unwrap()
}

fn entry(time: &str, level: &str, message: &str, extra: Value) -> String {
    let mut line = json!({ "time": time, "level": level, "message": message, "target": "app::test" });

    if let Value::Object(extra) = extra {
        line.as_object_mut().unwrap().extend(extra);
    }

    format!("{line}\n")
}

fn toast(kind: &str, message: &str) -> Value {
    json!({ "kind": kind, "message": message })
}

async fn put(disk: &storage::FakeDisk, name: &str, contents: impl Into<Vec<u8>>) -> laravel::Result<()> {
    disk.put(name, contents.into()).await?;
    // Modification times have a coarse resolution, and the listing is ordered by them.
    std::thread::sleep(std::time::Duration::from_millis(15));

    Ok(())
}

async fn files(disk: &storage::FakeDisk) -> Vec<String> {
    disk.files("").try_collect::<Vec<String>>().await.unwrap()
}

// 18.1 Log reader

#[laravel::test(app = app::testing::create_without_accounts)]
async fn files_are_listed_newest_modified_first_and_only_logs(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("logs")?;
    app.travel_to(today());
    put(&disk, YESTERDAY, "x").await?;
    put(&disk, "notes.txt", "x").await?;
    put(&disk, TODAY, "xyz").await?;

    app.get("/settings/logs")
        .await
        .assert_inertia()
        .component("Settings/Logs")
        .has_count("files", 2)
        .equals("files.0.name", TODAY)
        .equals("files.0.size", 3)
        .equals("files.0.writing", true)
        .equals("files.1.name", YESTERDAY)
        .equals("files.1.writing", false)
        .equals("file", TODAY)
        .etc();

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn with_no_log_files_there_is_nothing_to_read(app: Application) {
    let _disk = storage::fake("logs").unwrap();

    app.get("/settings/logs")
        .await
        .assert_inertia()
        .has_count("files", 0)
        .equals("file", json!(null))
        .missing("excerpt")
        .etc();
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn entries_come_newest_first_with_their_context_as_details(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("logs")?;
    app.travel_to(today());
    let log = [
        entry("2026-12-03T08:00:00Z", "info", "Booted", json!({})),
        entry(
            "2026-12-03T09:00:00Z",
            "error",
            "The backup failed unexpectedly",
            json!({ "fields": { "connection": 4 }, "error": { "type": "Boom" } }),
        ),
        entry("2026-12-03T09:30:00Z", "warning", "Slow", json!({})),
    ]
    .concat();
    put(&disk, TODAY, log).await?;

    let page = app.get("/settings/logs").await.assert_inertia();
    page.load_deferred_props().await.scope("excerpt", |excerpt| {
        excerpt
            .has_count("entries", 3)
            .equals("hasMore", false)
            .equals("partial", false)
            .equals("entries.0.summary", "Slow")
            .equals("entries.0.level", "warning")
            .equals("entries.0.details", json!(null))
            .equals("entries.1.summary", "The backup failed unexpectedly")
            .equals("entries.1.time", "2026-12-03T09:00:00Z")
            .satisfies("entries.1.details", |details: String| {
                details.contains("connection") && details.contains("Boom") && details.contains("app::test")
            })
            .equals("entries.2.summary", "Booted")
    });

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn level_and_search_narrow_the_entries_and_search_reaches_the_details(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("logs")?;
    app.travel_to(today());
    let log = [
        entry("2026-12-03T08:00:00Z", "info", "Booted", json!({})),
        entry(
            "2026-12-03T09:00:00Z",
            "error",
            "Failed",
            json!({ "fields": { "trace": "at Handler::run in src/jobs.rs" } }),
        ),
        entry("2026-12-03T09:30:00Z", "error", "Other failure", json!({})),
    ]
    .concat();
    put(&disk, TODAY, log).await?;

    let count = |uri: &'static str, expected: usize| {
        let app = &app;

        async move {
            app.get(uri)
                .await
                .assert_inertia()
                .load_deferred_props()
                .await
                .scope("excerpt", |excerpt| excerpt.has_count("entries", expected).etc());
        }
    };

    count("/settings/logs?level=error", 2).await;
    count("/settings/logs?level=info", 1).await;
    count("/settings/logs?level=bogus", 3).await;
    // Case-insensitive, over the summary and over the details.
    count("/settings/logs?q=FAIL", 2).await;
    count("/settings/logs?q=handler::RUN", 1).await;
    count("/settings/logs?level=info&q=fail", 0).await;

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn fifty_entries_come_at_a_time_and_show_more_raises_the_limit(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("logs")?;
    app.travel_to(today());
    let log: String = (0..120)
        .map(|number| entry("2026-12-03T08:00:00Z", "info", &format!("Entry {number}"), json!({})))
        .collect();
    put(&disk, TODAY, log).await?;

    let page = app.get("/settings/logs").await.assert_inertia();
    page.load_deferred_props().await.scope("excerpt", |excerpt| {
        excerpt
            .has_count("entries", 50)
            .equals("hasMore", true)
            .equals("entries.0.summary", "Entry 119")
            .etc()
    });
    app.get("/settings/logs?limit=100")
        .await
        .assert_inertia()
        .load_deferred_props()
        .await
        .scope("excerpt", |excerpt| {
            excerpt.has_count("entries", 100).equals("hasMore", true).etc()
        });
    app.get("/settings/logs?limit=150")
        .await
        .assert_inertia()
        .load_deferred_props()
        .await
        .scope("excerpt", |excerpt| {
            excerpt.has_count("entries", 120).equals("hasMore", false).etc()
        });

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn text_lines_and_continuations_still_read(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("logs")?;
    app.travel_to(today());
    put(
        &disk,
        TODAY,
        "2026-12-03T08:00:00.1Z  INFO laravel::request: GET /dashboard 200\n\
         2026-12-03T08:00:01.1Z ERROR app::jobs: It broke\n  at frame one\n  at frame two\n",
    )
    .await?;

    app.get("/settings/logs")
        .await
        .assert_inertia()
        .load_deferred_props()
        .await
        .scope("excerpt", |excerpt| {
            excerpt
                .has_count("entries", 2)
                .equals("entries.0.level", "error")
                .equals("entries.0.summary", "app::jobs: It broke")
                .satisfies("entries.0.details", |details: String| details.contains("at frame two"))
                .equals("entries.1.summary", "laravel::request: GET /dashboard 200")
                .etc()
        });

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_long_summary_is_cut_and_the_details_keep_the_whole_text(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("logs")?;
    app.travel_to(today());
    let long = "x".repeat(300);
    let huge = "y".repeat(30_000);
    let log = [
        entry("2026-12-03T08:00:00Z", "info", &long, json!({})),
        entry(
            "2026-12-03T09:00:00Z",
            "info",
            "Short",
            json!({ "fields": { "dump": huge } }),
        ),
    ]
    .concat();
    put(&disk, TODAY, log).await?;

    app.get("/settings/logs")
        .await
        .assert_inertia()
        .load_deferred_props()
        .await
        .scope("excerpt", |excerpt| {
            excerpt
                .satisfies("entries.0.details", |details: String| {
                    details.chars().count() == 20_001 && details.ends_with('…')
                })
                .satisfies("entries.1.summary", |summary: String| {
                    summary.chars().count() == 241 && summary.ends_with('…')
                })
                .satisfies("entries.1.details", |details: String| {
                    details.starts_with(&"x".repeat(300))
                })
                .etc()
        });

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_large_file_lists_only_the_last_five_mebibytes_and_says_so(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("logs")?;
    app.travel_to(today());
    let line = entry("2026-12-03T08:00:00Z", "info", &"m".repeat(900), json!({}));
    let count = (6 * 1024 * 1024) / line.len() + 10;
    put(&disk, TODAY, line.repeat(count)).await?;

    app.get("/settings/logs?limit=2000")
        .await
        .assert_inertia()
        .load_deferred_props()
        .await
        .scope("excerpt", |excerpt| {
            excerpt
                .equals("partial", true)
                // Every listed entry is whole: a cut first line would not parse and was dropped.
                .satisfies("entries", |entries: Vec<Value>| {
                    let whole = format!("{}…", "m".repeat(240));

                    entries.len() == 2000 && entries.iter().all(|entry| entry["summary"] == whole.as_str())
                })
                .equals("hasMore", true)
        });

    Ok(())
}

// 18.2 Download and delete

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_listed_file_downloads_as_plain_text_and_nothing_else_does(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("logs")?;
    app.travel_to(today());
    put(&disk, TODAY, "hello log\n").await?;
    put(&disk, ".env", "SECRET=1").await?;

    app.get(format!("/settings/logs/{TODAY}/download"))
        .await
        .assert_ok()
        .assert_header("content-type", "text/plain; charset=UTF-8")
        .assert_header("x-content-type-options", "nosniff")
        .assert_header_contains("content-disposition", "attachment")
        .assert_header_contains("content-disposition", TODAY)
        .assert_see("hello log");

    for name in [
        "..%2F.env",
        ".env",
        "nope.log",
        "%2e%2e%2fsecret.log",
        "laravel.2026-12-03.log.bak",
    ] {
        app.get(format!("/settings/logs/{name}/download"))
            .await
            .assert_not_found();
    }

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn todays_file_is_emptied_and_an_older_one_is_deleted(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("logs")?;
    app.travel_to(today());
    put(&disk, YESTERDAY, "old").await?;
    put(&disk, TODAY, "current").await?;

    app.delete(format!("/settings/logs/{TODAY}"))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("success", "Log file emptied."))
        .etc();
    assert_eq!(disk.get(TODAY).await?.len(), 0);

    app.delete(format!("/settings/logs/{YESTERDAY}"))
        .follow_redirects()
        .await
        .assert_inertia()
        .flash("toast", toast("success", "Log file deleted."))
        .etc();
    assert_eq!(files(&disk).await, vec![TODAY.to_owned()]);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn deleting_an_unlisted_name_touches_nothing(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("logs")?;
    app.travel_to(today());
    put(&disk, TODAY, "current").await?;
    put(&disk, "keep.txt", "x").await?;

    for name in ["keep.txt", "nope.log"] {
        app.delete(format!("/settings/logs/{name}"))
            .follow_redirects()
            .await
            .assert_inertia()
            .flash("toast", toast("danger", "That log file no longer exists."))
            .etc();
    }
    assert_eq!(files(&disk).await.len(), 2);

    Ok(())
}

#[laravel::test]
async fn the_logs_need_a_signed_in_administrator(app: Application) {
    for uri in ["/settings/logs", "/settings/logs/laravel.2026-12-03.log/download"] {
        app.get(uri).await.assert_redirect_to("/login");
    }
    app.delete("/settings/logs/laravel.2026-12-03.log")
        .await
        .assert_redirect_to("/login");
}
