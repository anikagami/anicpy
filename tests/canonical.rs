use app::models::{ListEntry, ListVersion, NewListEntry};
use app::services::canonical::json::{hash_form, snapshot_form};
use app::services::canonical::{
    CanonicalError, CanonicalList, Decision, EntryFormat, ListField, MediaEntry, compare, plan_backup,
};
use app::support::{ChangeSummary, MediaType, Provider};
use laravel::model::create;
use laravel::testing::prelude::*;
use serde_json::{Value, json};

fn fields(value: Value) -> serde_json::Map<String, Value> {
    value.as_object().expect("an object").clone()
}

fn entry(id: &str, title: &str, value: Value) -> MediaEntry {
    MediaEntry {
        provider_media_id: id.to_owned(),
        title: title.to_owned(),
        fields: fields(value),
    }
}

fn format(provider: Provider, media_type: MediaType) -> EntryFormat {
    EntryFormat::new(provider, media_type).expect("a supported media type")
}

fn mal() -> EntryFormat {
    format(Provider::MyAnimeList, MediaType::Anime)
}

fn mal_entry(id: &str, status: &str, score: i64) -> MediaEntry {
    entry(
        id,
        &format!("Title {id}"),
        json!({ "status": status, "score": score, "num_episodes_watched": 1 }),
    )
}

#[test]
fn the_hash_form_is_compact_and_writes_whole_floats_as_integers() {
    let value = json!({ "score": 85.0, "ratio": 0.5, "count": 3, "negative": -2.0, "list": [1.0, 2.5, null, true] });

    assert_eq!(
        hash_form(&value),
        r#"{"score":85,"ratio":0.5,"count":3,"negative":-2,"list":[1,2.5,null,true]}"#
    );
    assert_eq!(hash_form(&json!(-0.0)), "-0");
}

#[test]
fn slashes_and_non_ascii_text_stay_raw_while_control_characters_and_line_terminators_are_escaped() {
    let value = json!({ "url": "a/b", "title": "カウボーイ é", "text": "q\"uote\\ \n\t\r \u{8}\u{c}\u{1f} \u{2028}\u{2029} \u{7f}" });

    assert_eq!(
        hash_form(&value),
        "{\"url\":\"a/b\",\"title\":\"カウボーイ é\",\"text\":\"q\\\"uote\\\\ \\n\\t\\r \\b\\f\\u001f \\u2028\\u2029 \u{7f}\"}"
    );
}

#[test]
fn objects_keep_their_insertion_order_in_both_forms() {
    let mut map = serde_json::Map::new();
    for key in ["zeta", "alpha", "mid"] {
        map.insert(key.to_owned(), json!(1));
    }
    let value = Value::Object(map);

    assert_eq!(hash_form(&value), r#"{"zeta":1,"alpha":1,"mid":1}"#);
    assert_eq!(
        snapshot_form(&value),
        "{\n    \"zeta\": 1,\n    \"alpha\": 1,\n    \"mid\": 1\n}"
    );
}

#[test]
fn the_snapshot_form_is_pretty_with_four_spaces_and_empty_containers_inline() {
    let value = json!({ "a": [1, [], {}], "b": { "score": 85.0 } });

    assert_eq!(
        snapshot_form(&value),
        "{\n    \"a\": [\n        1,\n        [],\n        {}\n    ],\n    \"b\": {\n        \"score\": 85\n    }\n}"
    );
}

/// Frozen expected values, generated once by an independent reference implementation of the spec that shared
/// no code with this crate. Editing them means the canonical format changed.
fn vectors() -> Value {
    serde_json::from_str(include_str!("fixtures/hashing/vectors.json")).expect("the vectors parse")
}

fn vector_entries(case: &Value) -> Vec<MediaEntry> {
    case["entries"]
        .as_array()
        .unwrap()
        .iter()
        .map(|item| MediaEntry {
            provider_media_id: item["provider_media_id"].as_str().unwrap().to_owned(),
            title: item["title"].as_str().unwrap().to_owned(),
            fields: fields(item["fields"].clone()),
        })
        .collect()
}

fn vector_format(case: &Value) -> EntryFormat {
    let provider = Provider::from_identifier(case["provider"].as_str().unwrap()).unwrap();
    let media_type = match case["media_type"].as_str().unwrap() {
        "anime" => MediaType::Anime,
        _ => MediaType::Manga,
    };

    format(provider, media_type)
}

#[test]
fn every_vector_reproduces_the_normalized_records_and_hashes_byte_for_byte() {
    let vectors = vectors();
    let cases = vectors.as_object().unwrap();
    assert_eq!(cases.len(), 5, "one case per provider and media type");

    for (name, case) in cases {
        let format = vector_format(case);
        let list = CanonicalList::build(format, vector_entries(case)).unwrap();
        let ids: Vec<_> = list
            .entries
            .iter()
            .map(|entry| entry.provider_media_id.as_str())
            .collect();

        let expected_hashes = case["entry_hashes"].as_object().unwrap();
        assert_eq!(
            ids,
            expected_hashes.keys().collect::<Vec<_>>(),
            "{name}: binary id order"
        );

        for (position, entry) in list.entries.iter().enumerate() {
            assert_eq!(
                Value::Object(entry.fields.clone()),
                case["normalized"][position],
                "{name}: record {}",
                entry.provider_media_id
            );
            assert_eq!(
                Value::String(entry.hash.clone()),
                expected_hashes[&entry.provider_media_id],
                "{name}: hash of {}",
                entry.provider_media_id
            );
        }

        assert_eq!(
            Value::String(list.content_hash.clone()),
            case["content_hash"],
            "{name}: list hash"
        );
    }
}

#[test]
fn the_snapshot_text_of_every_vector_matches_phps_pretty_output() {
    let vectors = vectors();

    for (name, case) in vectors.as_object().unwrap() {
        let format = vector_format(case);
        let media_type = format.media_type();
        let list = CanonicalList::build(format, vector_entries(case)).unwrap();

        let document = json!({
            "schema_version": 3,
            "provider": format.provider().identifier(),
            "media_type": if media_type == MediaType::Anime { "anime" } else { "manga" },
            "account_id": "1",
            "username": "demo",
            "backup_version": 1,
            "created_at": "2026-12-02T10:00:00Z",
            "content_hash": list.content_hash,
            "hash_format_version": 3,
            "entry_count": list.entries.len(),
            "change_summary": { "added": list.entries.len(), "removed": 0, "updated": 0 },
            media_type.list_key(): list.entries.iter().map(|entry| entry.export(media_type.id_key())).collect::<Vec<_>>(),
        });

        assert_eq!(snapshot_form(&document), case["snapshot"].as_str().unwrap(), "{name}");
    }
}

#[test]
fn normalizing_a_normalized_record_changes_nothing() {
    let vectors = vectors();

    for (name, case) in vectors.as_object().unwrap() {
        let format = vector_format(case);

        for record in case["normalized"].as_array().unwrap() {
            let once = fields(record.clone());

            assert_eq!(format.normalize(&once).unwrap(), once, "{name}");
        }
    }
}

#[test]
fn a_whole_number_score_hashes_the_same_as_a_float_or_an_integer() {
    let format = format(Provider::AniList, MediaType::Anime);
    let list = |score: Value| {
        CanonicalList::build(
            format,
            vec![entry("1", "A", json!({ "status": "CURRENT", "score": score }))],
        )
        .unwrap()
        .content_hash
    };

    assert_eq!(list(json!(85)), list(json!(85.0)));
    assert_eq!(list(json!(85)), list(json!("85.00")));
    assert_ne!(list(json!(85)), list(json!(85.01)));
}

#[test]
fn entries_are_sorted_by_id_in_binary_string_order() {
    let list = CanonicalList::build(
        mal(),
        ["9", "10", "2", "100", "B", "a"]
            .map(|id| mal_entry(id, "completed", 5))
            .to_vec(),
    )
    .unwrap();
    let ids: Vec<_> = list
        .entries
        .iter()
        .map(|entry| entry.provider_media_id.as_str())
        .collect();

    assert_eq!(ids, ["10", "100", "2", "9", "B", "a"]);
}

#[test]
fn a_duplicate_provider_id_is_an_error() {
    let error = CanonicalList::build(
        mal(),
        vec![mal_entry("7", "a", 1), mal_entry("8", "a", 1), mal_entry("7", "b", 2)],
    )
    .unwrap_err();

    assert_eq!(error, CanonicalError::DuplicateId("7".into()));
    assert_eq!(error.to_string(), "The list contains provider ID [7] more than once.");
}

#[test]
fn an_empty_list_is_valid_and_hashes_the_empty_entry_list() {
    let list = CanonicalList::build(mal(), Vec::new()).unwrap();

    assert!(list.entries.is_empty());
    // sha256 of {"entries":[],"format_version":3}
    assert_eq!(
        list.content_hash,
        "5144223b3c4e5f32408b71dc05d97eb2b54f99c95b6643ee06d2b0ad48afc85b"
    );
}

#[test]
fn display_only_fields_and_entry_order_never_change_the_list_hash() {
    let base = vec![
        entry(
            "1",
            "One",
            json!({ "status": "completed", "score": 8, "media_type": "tv", "num_episodes": 12, "tags": ["b", "a"] }),
        ),
        entry("2", "Two", json!({ "status": "watching", "score": 0 })),
    ];
    let reordered_and_relabelled = vec![
        entry("2", "Renamed", json!({ "status": "watching", "score": 0 })),
        entry(
            "1",
            "Other title",
            json!({ "status": "completed", "score": 8, "media_type": "ova", "num_episodes": 13, "tags": ["a", "b"], "updated_at": "later" }),
        ),
    ];

    assert_eq!(
        CanonicalList::build(mal(), base).unwrap().content_hash,
        CanonicalList::build(mal(), reordered_and_relabelled)
            .unwrap()
            .content_hash
    );
}

#[test]
fn a_change_to_the_accounts_own_data_changes_the_hash() {
    let hash = |score| {
        CanonicalList::build(mal(), vec![mal_entry("1", "completed", score)])
            .unwrap()
            .content_hash
    };

    assert_ne!(hash(8), hash(9));
}

#[test]
fn invalid_scores_and_dates_fail_with_the_specified_messages() {
    let anica = format(Provider::Anica, MediaType::Anime);
    let message = |format: EntryFormat, value: Value| format.normalize(&fields(value)).unwrap_err().to_string();

    assert_eq!(
        message(anica, json!({ "score": "abc" })),
        "A score must be a finite number."
    );
    assert_eq!(
        message(anica, json!({ "score": true })),
        "A score must be a finite number."
    );
    assert_eq!(
        message(anica, json!({ "started_at": "2026-02-30" })),
        "A date must be a calendar date."
    );
    assert_eq!(
        message(anica, json!({ "completed_at": "2026-02" })),
        "A date must be a calendar date."
    );
    assert_eq!(
        message(mal(), json!({ "start_date": "2026-13" })),
        "A date must be a year, a month or a calendar date."
    );
    assert_eq!(
        message(
            format(Provider::AniList, MediaType::Manga),
            json!({ "completedAt": "20" })
        ),
        "A date must be a year, a month or a calendar date."
    );
}

#[test]
fn partial_dates_are_kept_as_written() {
    let record = mal()
        .normalize(&fields(json!({ "start_date": "2017-05", "finish_date": "2017" })))
        .unwrap();

    assert_eq!(record["start_date"], "2017-05");
    assert_eq!(record["finish_date"], "2017");
}

#[test]
fn anica_scores_have_exactly_two_decimals_and_zero_means_nothing_for_the_other_providers() {
    let anica = format(Provider::Anica, MediaType::Anime);
    let score = |value: Value| anica.normalize(&fields(json!({ "score": value }))).unwrap()["score"].clone();

    assert_eq!(score(json!(8)), "8.00");
    assert_eq!(score(json!(8.0)), "8.00");
    assert_eq!(score(json!("8.00")), "8.00");
    assert_eq!(score(json!(null)), Value::Null);

    let mal = mal()
        .normalize(&fields(json!({ "score": 0, "num_episodes": 0 })))
        .unwrap();
    assert_eq!(
        (mal["score"].clone(), mal["num_episodes"].clone()),
        (Value::Null, Value::Null)
    );

    let anilist = format(Provider::AniList, MediaType::Anime)
        .normalize(&fields(json!({ "score": 0, "advancedScores": { "Story": 0 } })))
        .unwrap();
    assert_eq!(
        (anilist["score"].clone(), anilist["advancedScores"].clone()),
        (Value::Null, Value::Null)
    );
}

#[test]
fn anilist_anime_does_not_keep_custom_lists_but_manga_does() {
    let input = fields(json!({ "customLists": { "Favourites": true, "Skipped": false } }));

    let anime = format(Provider::AniList, MediaType::Anime).normalize(&input).unwrap();
    let manga = format(Provider::AniList, MediaType::Manga).normalize(&input).unwrap();

    assert!(!anime.contains_key("customLists"));
    assert_eq!(manga["customLists"], json!(["Favourites"]));
}

#[test]
fn anica_has_no_manga_format() {
    assert!(EntryFormat::new(Provider::Anica, MediaType::Manga).is_none());
}

#[test]
fn formats_name_the_paths_and_labels_the_list_browser_shows() {
    let anica = format(Provider::Anica, MediaType::Anime);
    assert_eq!(anica.path(ListField::Notes), Some("note.body"));
    assert_eq!(anica.path(ListField::ChaptersRead), None);
    assert_eq!(
        anica.personal_details()[0],
        ("watched_episode_numbers", "Watched episode numbers")
    );

    let manga = format(Provider::AniList, MediaType::Manga);
    assert_eq!(manga.path(ListField::VolumesRead), Some("progressVolumes"));
    assert_eq!(manga.path(ListField::EpisodesWatched), None);
    assert!(manga.personal_details().contains(&("repeat", "Rereads")));

    let mal_manga = format(Provider::MyAnimeList, MediaType::Manga);
    assert_eq!(mal_manga.path(ListField::ChaptersTotal), Some("num_chapters"));
    assert_eq!(mal_manga.media_details().len(), 6);
}

#[test]
fn comparing_lists_finds_added_removed_and_updated_entries_ordered_by_id() {
    let before = CanonicalList::build(
        mal(),
        vec![
            mal_entry("3", "watching", 5),
            mal_entry("1", "completed", 8),
            mal_entry("2", "completed", 7),
            mal_entry("10", "completed", 7),
        ],
    )
    .unwrap();
    let after = CanonicalList::build(
        mal(),
        vec![
            mal_entry("1", "completed", 8),
            mal_entry("2", "dropped", 7),
            mal_entry("10", "completed", 9),
            mal_entry("4", "watching", 1),
            mal_entry("11", "watching", 1),
        ],
    )
    .unwrap();

    let changes = compare(&before, &after).unwrap();
    let ids = |entries: &[app::services::canonical::CanonicalEntry]| {
        entries
            .iter()
            .map(|entry| entry.provider_media_id.clone())
            .collect::<Vec<_>>()
    };

    assert_eq!(ids(&changes.added), ["11", "4"]);
    assert_eq!(ids(&changes.removed), ["3"]);
    assert_eq!(
        changes
            .updated
            .iter()
            .map(|update| update.after.provider_media_id.as_str())
            .collect::<Vec<_>>(),
        ["10", "2"]
    );
    assert_eq!(
        changes.summary(),
        ChangeSummary {
            added: 2,
            removed: 1,
            updated: 2
        }
    );
}

#[test]
fn an_updated_entry_lists_each_changed_field_sorted_with_strict_equality() {
    let before = CanonicalList::build(
        mal(),
        vec![entry(
            "1",
            "A",
            json!({ "status": "watching", "score": 5, "num_episodes_watched": 3, "tags": ["x"], "priority": 0 }),
        )],
    )
    .unwrap();
    let after = CanonicalList::build(
        mal(),
        vec![entry("1", "A", json!({ "status": "completed", "score": 5, "num_episodes_watched": 12, "tags": ["x", "y"], "priority": null }))],
    )
    .unwrap();

    let update = &compare(&before, &after).unwrap().updated[0];
    let changed: Vec<_> = update
        .fields
        .iter()
        .map(|change| (change.field.as_str(), change.before.clone(), change.after.clone()))
        .collect();

    assert_eq!(
        changed,
        vec![
            ("num_episodes_watched", json!(3), json!(12)),
            ("priority", json!(0), Value::Null),
            ("status", json!("watching"), json!("completed")),
            ("tags", json!(["x"]), json!(["x", "y"])),
        ]
    );
}

#[test]
fn lists_hashed_under_different_format_versions_refuse_to_compare() {
    let list = CanonicalList::build(mal(), vec![mal_entry("1", "a", 1)]).unwrap();
    let mut older = list.clone();
    older.hash_format_version = 2;

    assert!(compare(&older, &list).is_err());
}

#[laravel::test]
async fn canonicalizing_off_the_async_runtime_gives_the_same_list(_app: Application) -> laravel::Result<()> {
    let entries = vec![mal_entry("2", "a", 1), mal_entry("1", "b", 2)];

    let list = CanonicalList::canonicalize(mal(), entries.clone()).await?;

    assert_eq!(list, CanonicalList::build(mal(), entries).unwrap());

    let duplicate = CanonicalList::canonicalize(mal(), vec![mal_entry("1", "a", 1), mal_entry("1", "a", 1)]).await;
    assert!(duplicate.unwrap_err().to_string().contains("more than once"));

    Ok(())
}

async fn store_version(number: u32, hash_format_version: u16, list: &CanonicalList) -> laravel::Result<ListVersion> {
    let version = create!(ListVersion::factory() {
        version_number: number,
        content_hash: &list.content_hash,
        hash_format_version: hash_format_version,
        entry_count: list.entries.len() as u32,
    })
    .await?;

    let rows = list
        .entries
        .iter()
        .map(|entry| NewListEntry {
            provider_media_id: entry.provider_media_id.clone(),
            title: entry.title.clone(),
            entry_hash: entry.hash.clone(),
            data: Value::Object(entry.fields.clone()),
        })
        .collect();
    ListEntry::insert_all(&version, rows).await?;

    Ok(version)
}

#[laravel::test]
async fn the_first_list_is_version_one_whatever_it_holds(_app: Application) -> laravel::Result<()> {
    let plan = plan_backup(mal(), None, vec![mal_entry("1", "a", 1), mal_entry("2", "a", 1)]).await?;
    assert_eq!((plan.decision, plan.version_number), (Decision::Initial, Some(1)));
    assert_eq!(
        plan.summary(),
        ChangeSummary {
            added: 2,
            removed: 0,
            updated: 0
        }
    );

    let empty = plan_backup(mal(), None, Vec::new()).await?;
    assert_eq!((empty.decision, empty.version_number), (Decision::Initial, Some(1)));
    assert!(empty.changes.is_empty());

    Ok(())
}

#[laravel::test]
async fn a_reordered_or_display_only_change_is_unchanged_and_stores_nothing(_app: Application) -> laravel::Result<()> {
    let stored = CanonicalList::build(
        mal(),
        vec![
            entry(
                "1",
                "One",
                json!({ "status": "completed", "score": 8, "num_episodes": 12 }),
            ),
            mal_entry("2", "a", 1),
        ],
    )?;
    let version = store_version(4, 3, &stored).await?;

    let fetched = vec![
        mal_entry("2", "a", 1),
        entry(
            "1",
            "Renamed",
            json!({ "status": "completed", "score": 8, "num_episodes": 24, "media_type": "movie" }),
        ),
    ];
    let plan = plan_backup(mal(), Some(&version), fetched).await?;

    assert_eq!((plan.decision, plan.version_number), (Decision::Unchanged, None));
    assert!(plan.changes.is_empty());

    Ok(())
}

#[laravel::test]
async fn a_change_creates_the_next_version_with_a_summary(_app: Application) -> laravel::Result<()> {
    let stored = CanonicalList::build(mal(), vec![mal_entry("1", "watching", 5), mal_entry("2", "a", 1)])?;
    let version = store_version(4, 3, &stored).await?;

    let plan = plan_backup(
        mal(),
        Some(&version),
        vec![mal_entry("1", "completed", 5), mal_entry("3", "a", 1)],
    )
    .await?;

    assert_eq!((plan.decision, plan.version_number), (Decision::Changed, Some(5)));
    assert_eq!(
        plan.summary(),
        ChangeSummary {
            added: 1,
            removed: 1,
            updated: 1
        }
    );

    Ok(())
}

#[laravel::test]
async fn returning_to_older_content_after_another_version_is_a_normal_change(_app: Application) -> laravel::Result<()> {
    let original = vec![mal_entry("1", "watching", 5)];
    let current = CanonicalList::build(mal(), vec![mal_entry("1", "completed", 9)])?;
    let version = store_version(2, 3, &current).await?;

    let plan = plan_backup(mal(), Some(&version), original).await?;

    assert_eq!((plan.decision, plan.version_number), (Decision::Changed, Some(3)));

    Ok(())
}

#[laravel::test]
async fn a_version_stored_under_an_older_format_is_reread_before_deciding(_app: Application) -> laravel::Result<()> {
    let stored = CanonicalList::build(mal(), vec![mal_entry("1", "watching", 5)])?;
    // The hash differs in the old format, but the entries are semantically the same.
    let mut old = stored.clone();
    old.content_hash = "0".repeat(64);
    let version = store_version(1, 2, &old).await?;

    let same = plan_backup(mal(), Some(&version), vec![mal_entry("1", "watching", 5)]).await?;
    assert_eq!(same.decision, Decision::Unchanged);

    let different = plan_backup(mal(), Some(&version), vec![mal_entry("1", "watching", 6)]).await?;
    assert_eq!(
        (different.decision, different.version_number),
        (Decision::Changed, Some(2))
    );

    Ok(())
}

fn snapshot_document(entries: Value) -> Value {
    json!({ "schema_version": 3, "provider": "mal", "media_type": "anime", "animelist": entries })
}

#[test]
fn a_snapshot_document_becomes_a_canonical_list_like_any_other_source() {
    let vectors = vectors();
    let case = &vectors["anilist_manga"];
    let list = CanonicalList::build(vector_format(case), vector_entries(case)).unwrap();
    let document = serde_json::from_str::<Value>(case["snapshot"].as_str().unwrap()).unwrap();

    let read = CanonicalList::from_snapshot(vector_format(case), &document).unwrap();

    assert_eq!(read, list);
    assert_eq!(read.content_hash, case["content_hash"].as_str().unwrap());
}

#[test]
fn unreadable_snapshot_documents_fail_with_the_specified_messages() {
    let message = |document: Value| CanonicalList::from_snapshot(mal(), &document).unwrap_err().to_string();

    let unsupported = "The snapshot file is not a snapshot this version of the application understands.";
    assert_eq!(message(json!({ "schema_version": 2, "animelist": [] })), unsupported);
    assert_eq!(message(json!({ "schema_version": 3, "mangalist": [] })), unsupported);
    assert_eq!(
        message(json!({ "schema_version": 3, "animelist": "nope" })),
        unsupported
    );

    let entry = "The snapshot file holds an entry that cannot be read.";
    assert_eq!(message(snapshot_document(json!([{ "title": "No id" }]))), entry);
    assert_eq!(message(snapshot_document(json!([{ "provider_anime_id": "1" }]))), entry);
    assert_eq!(message(snapshot_document(json!(["text"]))), entry);

    let list = "The snapshot file could not be read as a list.";
    assert_eq!(
        message(snapshot_document(json!([
            { "provider_anime_id": "1", "title": "A" },
            { "provider_anime_id": "1", "title": "A" },
        ]))),
        list
    );
    assert_eq!(
        message(snapshot_document(
            json!([{ "provider_anime_id": "1", "title": "A", "start_date": "nope" }])
        )),
        list
    );
}

#[laravel::test]
async fn a_stored_version_reads_back_as_the_list_that_was_stored(_app: Application) -> laravel::Result<()> {
    let stored = CanonicalList::build(mal(), vec![mal_entry("5", "a", 3), mal_entry("12", "b", 4)])?;
    let version = store_version(1, 3, &stored).await?;

    assert_eq!(CanonicalList::of_version(mal(), &version).await?, stored);

    Ok(())
}
