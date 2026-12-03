use std::fmt::Debug;

use app::support::{
    AuthenticationType, BackupSchedule, ConnectionStatus, MediaType, ProviderError, RunStatus, Trigger,
};
use laravel::db;
use laravel::testing::prelude::*;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::json;

fn assert_persisted<T>(cases: &[(T, &str)])
where
    T: Serialize + DeserializeOwned + PartialEq + Debug + Copy,
{
    for (value, text) in cases {
        assert_eq!(serde_json::to_value(value).unwrap(), json!(text), "{value:?}");
        assert_eq!(&serde_json::from_value::<T>(json!(text)).unwrap(), value, "{text}");
    }
}

#[test]
fn enums_serialize_to_the_strings_stored_in_the_database() {
    assert_persisted(&[(MediaType::Anime, "anime"), (MediaType::Manga, "manga")]);
    assert_persisted(&[
        (BackupSchedule::Manual, "manual"),
        (BackupSchedule::Weekly, "weekly"),
        (BackupSchedule::EveryTwoWeeks, "every_2_weeks"),
        (BackupSchedule::Monthly, "monthly"),
    ]);
    assert_persisted(&[
        (ConnectionStatus::Connected, "connected"),
        (ConnectionStatus::ReauthorizationRequired, "reauthorization_required"),
        (ConnectionStatus::Disconnected, "disconnected"),
    ]);
    assert_persisted(&[(Trigger::Manual, "manual"), (Trigger::Scheduled, "scheduled")]);
    assert_persisted(&[
        (RunStatus::Running, "running"),
        (RunStatus::Completed, "completed"),
        (RunStatus::Failed, "failed"),
    ]);
    assert_persisted(&[
        (AuthenticationType::DeviceOauth, "device_oauth"),
        (AuthenticationType::AuthorizationCode, "authorization_code"),
        (AuthenticationType::Pat, "pat"),
    ]);
}

#[test]
fn an_unknown_stored_string_is_rejected() {
    assert!(serde_json::from_value::<BackupSchedule>(json!("daily")).is_err());
    assert!(serde_json::from_value::<RunStatus>(json!("Completed")).is_err());
}

#[test]
fn media_types_know_their_list_keys_id_keys_and_archive_directories() {
    assert_eq!(MediaType::Anime.list_key(), "animelist");
    assert_eq!(MediaType::Manga.list_key(), "mangalist");
    assert_eq!(MediaType::Anime.id_key(), "provider_anime_id");
    assert_eq!(MediaType::Manga.id_key(), "provider_manga_id");
    assert_eq!(MediaType::Anime.archive_directory(), None);
    assert_eq!(MediaType::Manga.archive_directory(), Some("manga"));
    assert_eq!(MediaType::Anime.label(), "Anime");
    assert_eq!(MediaType::Manga.label(), "Manga");
    assert_eq!(MediaType::ALL, [MediaType::Anime, MediaType::Manga]);
}

#[test]
fn schedules_have_fixed_intervals_and_labels() {
    for (schedule, days, label) in [
        (BackupSchedule::Manual, None, "Manual only"),
        (BackupSchedule::Weekly, Some(7), "Weekly"),
        (BackupSchedule::EveryTwoWeeks, Some(14), "Every two weeks"),
        (BackupSchedule::Monthly, Some(30), "Monthly (every 30 days)"),
    ] {
        assert_eq!(schedule.interval_days(), days, "{schedule:?}");
        assert_eq!(schedule.label(), label, "{schedule:?}");
    }
}

#[test]
fn provider_errors_display_only_their_message() {
    let failed = ProviderError::message("MyAnimeList could not be reached.");
    let rejected = ProviderError::reauthorization_required("Anica rejected the access token.");

    assert_eq!(failed.to_string(), "MyAnimeList could not be reached.");
    assert_eq!(rejected.to_string(), "Anica rejected the access token.");
    assert!(!failed.requires_reauthorization());
    assert!(rejected.requires_reauthorization());
}

#[laravel::test]
async fn the_database_stores_the_serde_names(_app: Application) -> laravel::Result<()> {
    let schedule = BackupSchedule::EveryTwoWeeks;
    let authentication = AuthenticationType::DeviceOauth;

    let stored = db::query!("SELECT {schedule} || ' ' || {authentication}")
        .scalar::<String>()
        .await?;

    assert_eq!(stored.as_deref(), Some("every_2_weeks device_oauth"));

    Ok(())
}
