use app::models::{BackupSettings, DisplaySettings, ListView, Setting};
use app::support::BackupSchedule;
use laravel::testing::prelude::*;
use serde_json::{Value, json};

async fn store(key: &str, value: Value) -> laravel::Result<()> {
    Setting::put(key, Some(value)).await
}

#[laravel::test]
async fn a_new_installation_reads_the_documented_defaults(_app: Application) -> laravel::Result<()> {
    let backups = BackupSettings::load().await?;

    assert_eq!(backups.timezone, "UTC");
    assert_eq!(backups.default_schedule, BackupSchedule::Weekly);
    assert_eq!(backups.default_keep_last, Some(3));
    assert_eq!(backups.default_max_age_days, None);
    assert!(!backups.reports_status_to_anica);
    assert_eq!(DisplaySettings::load().await?.list_view, ListView::Paginated);

    Ok(())
}

#[laravel::test]
async fn stored_values_are_read_back(_app: Application) -> laravel::Result<()> {
    store("timezone", json!("Asia/Tokyo")).await?;
    store("default_schedule", json!("every_2_weeks")).await?;
    store("default_retention_keep_last", json!(10)).await?;
    store("default_retention_max_age_days", json!(90)).await?;
    store("report_status_to_anica", json!(true)).await?;
    store("list_view", json!("full")).await?;

    let backups = BackupSettings::load().await?;

    assert_eq!(backups.timezone, "Asia/Tokyo");
    assert_eq!(backups.default_schedule, BackupSchedule::EveryTwoWeeks);
    assert_eq!(backups.default_keep_last, Some(10));
    assert_eq!(backups.default_max_age_days, Some(90));
    assert!(backups.reports_status_to_anica);
    assert_eq!(DisplaySettings::load().await?.list_view, ListView::Full);

    Ok(())
}

#[laravel::test]
async fn keep_last_distinguishes_absent_from_stored_empty_from_invalid(_app: Application) -> laravel::Result<()> {
    assert_eq!(BackupSettings::load().await?.default_keep_last, Some(3), "absent");

    Setting::put("default_retention_keep_last", None).await?;
    assert_eq!(BackupSettings::load().await?.default_keep_last, None, "stored empty");

    store("default_retention_keep_last", Value::Null).await?;
    assert_eq!(
        BackupSettings::load().await?.default_keep_last,
        None,
        "stored JSON null"
    );

    for invalid in [
        json!(0),
        json!(-4),
        json!(100_001),
        json!(2.5),
        json!("5"),
        json!(true),
        json!([1]),
    ] {
        store("default_retention_keep_last", invalid.clone()).await?;
        assert_eq!(BackupSettings::load().await?.default_keep_last, Some(3), "{invalid}");
    }

    store("default_retention_keep_last", json!(100_000)).await?;
    assert_eq!(BackupSettings::load().await?.default_keep_last, Some(100_000));

    Ok(())
}

#[laravel::test]
async fn max_age_is_unlimited_unless_a_valid_number_is_stored(_app: Application) -> laravel::Result<()> {
    Setting::put("default_retention_max_age_days", None).await?;
    assert_eq!(BackupSettings::load().await?.default_max_age_days, None);

    for invalid in [json!(0), json!(36_501), json!("30"), json!(1.5), json!(false)] {
        store("default_retention_max_age_days", invalid.clone()).await?;
        assert_eq!(BackupSettings::load().await?.default_max_age_days, None, "{invalid}");
    }

    store("default_retention_max_age_days", json!(36_500)).await?;
    assert_eq!(BackupSettings::load().await?.default_max_age_days, Some(36_500));

    Ok(())
}

#[laravel::test]
async fn reporting_is_on_only_for_exactly_true(_app: Application) -> laravel::Result<()> {
    for not_true in [json!(false), json!("true"), json!(1), json!("on"), Value::Null] {
        store("report_status_to_anica", not_true.clone()).await?;
        assert!(!BackupSettings::load().await?.reports_status_to_anica, "{not_true}");
    }

    store("report_status_to_anica", json!(true)).await?;
    assert!(BackupSettings::load().await?.reports_status_to_anica);

    Ok(())
}

#[laravel::test]
async fn invalid_timezones_schedules_and_views_read_as_the_default(_app: Application) -> laravel::Result<()> {
    for invalid in [json!("Mars/Phobos"), json!(""), json!(5), json!(null)] {
        store("timezone", invalid.clone()).await?;
        assert_eq!(BackupSettings::load().await?.timezone, "UTC", "{invalid}");
    }

    for invalid in [json!("daily"), json!("Weekly"), json!(7), json!(null)] {
        store("default_schedule", invalid.clone()).await?;
        assert_eq!(
            BackupSettings::load().await?.default_schedule,
            BackupSchedule::Weekly,
            "{invalid}"
        );
    }

    for invalid in [json!("everything"), json!("Full"), json!(true), json!(null)] {
        store("list_view", invalid.clone()).await?;
        assert_eq!(
            DisplaySettings::load().await?.list_view,
            ListView::Paginated,
            "{invalid}"
        );
    }

    Ok(())
}

#[laravel::test]
async fn the_historical_list_view_key_is_not_read(_app: Application) -> laravel::Result<()> {
    store("anime_list_view", json!("full")).await?;

    assert_eq!(DisplaySettings::load().await?.list_view, ListView::Paginated);

    Ok(())
}

#[laravel::test]
async fn putting_a_key_twice_keeps_one_row(_app: Application) -> laravel::Result<()> {
    store("timezone", json!("Asia/Tokyo")).await?;
    store("timezone", json!("Europe/Paris")).await?;

    assert_eq!(BackupSettings::load().await?.timezone, "Europe/Paris");
    assert_eq!(Setting::query().filter(Setting::key.eq("timezone")).count().await?, 1);

    Ok(())
}

#[laravel::test]
async fn resetting_deletes_only_its_own_keys(_app: Application) -> laravel::Result<()> {
    for key in [
        "timezone",
        "default_schedule",
        "default_retention_keep_last",
        "default_retention_max_age_days",
        "report_status_to_anica",
        "list_view",
        "unrelated",
    ] {
        store(key, json!("monthly")).await?;
    }

    BackupSettings::reset().await?;

    let remaining: Vec<_> = Setting::query()
        .order_by(Setting::key.asc())
        .get()
        .await?
        .into_iter()
        .map(|setting| setting.key)
        .collect();
    assert_eq!(remaining, ["list_view", "unrelated"]);

    DisplaySettings::reset().await?;

    assert_eq!(Setting::query().count().await?, 1);
    assert_eq!(BackupSettings::load().await?.default_keep_last, Some(3));

    Ok(())
}
