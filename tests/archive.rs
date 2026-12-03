use std::os::unix::fs::PermissionsExt;
use std::sync::Arc;
use std::{fs, process};

use app::services::archive::{
    ArchiveError, ArchiveLocation, ArchiveReader, ArchiveSource, ArchiveWriter, BuiltArchive, gzip,
};
use app::services::canonical::{CanonicalList, EntryFormat, MediaEntry};
use app::support::{ChangeSummary, MediaType, Provider, sha256_hex};
use laravel::storage;
use laravel::str::{Uuid, uuid};
use laravel::stream::TryStreamExt;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use serde_json::{Value, json};

fn timestamp(text: &str) -> Timestamp {
    text.parse().expect("a timestamp")
}

fn entry(id: &str, status: &str) -> MediaEntry {
    MediaEntry {
        provider_media_id: id.to_owned(),
        title: format!("Title {id}"),
        fields: json!({ "status": status, "score": 8 }).as_object().unwrap().clone(),
    }
}

fn list(provider: Provider, media_type: MediaType, ids: &[&str]) -> Arc<CanonicalList> {
    let format = EntryFormat::new(provider, media_type).unwrap();
    let entries = ids.iter().map(|id| entry(id, "completed")).collect();

    Arc::new(CanonicalList::build(format, entries).unwrap())
}

fn source(list: Arc<CanonicalList>) -> ArchiveSource {
    ArchiveSource {
        change_summary: ChangeSummary {
            added: list.entries.len() as u32,
            removed: 0,
            updated: 0,
        },
        list,
        account_id: "42".into(),
        username: "demo".into(),
        version_number: 3,
        created_at: timestamp("2026-12-02T10:00:00Z"),
    }
}

fn location(provider: &str, media_type: MediaType, version: u32) -> ArchiveLocation {
    ArchiveLocation::new(
        provider,
        &uuid(),
        media_type,
        timestamp("2026-11-27T03:00:00Z"),
        version,
    )
    .unwrap()
}

fn decompress(archive: &BuiltArchive) -> Vec<u8> {
    gzip::decompress(&archive.bytes).expect("a valid gzip member")
}

#[test]
fn the_document_has_the_specified_keys_in_order_and_ascending_entries() {
    let document = source(list(Provider::MyAnimeList, MediaType::Anime, &["9", "10", "2"])).document();
    let parsed: Value = serde_json::from_str(&document).unwrap();

    let keys: Vec<_> = parsed.as_object().unwrap().keys().map(String::as_str).collect();
    assert_eq!(
        keys,
        [
            "schema_version",
            "provider",
            "media_type",
            "account_id",
            "username",
            "backup_version",
            "created_at",
            "content_hash",
            "hash_format_version",
            "entry_count",
            "change_summary",
            "animelist",
        ]
    );
    assert_eq!(parsed["provider"], "mal");
    assert_eq!(parsed["backup_version"], 3);
    assert_eq!(parsed["created_at"], "2026-12-02T10:00:00Z");
    assert_eq!(parsed["entry_count"], 3);

    let ids: Vec<_> = parsed["animelist"]
        .as_array()
        .unwrap()
        .iter()
        .map(|entry| entry["provider_anime_id"].as_str().unwrap())
        .collect();
    assert_eq!(ids, ["10", "2", "9"]);
    assert_eq!(
        parsed["animelist"][0].as_object().unwrap().keys().next().unwrap(),
        "provider_anime_id"
    );
}

#[test]
fn a_manga_document_uses_the_manga_keys() {
    let parsed: Value =
        serde_json::from_str(&source(list(Provider::AniList, MediaType::Manga, &["5"])).document()).unwrap();

    assert_eq!(parsed["media_type"], "manga");
    assert!(parsed.get("animelist").is_none());
    assert_eq!(parsed["mangalist"][0]["provider_manga_id"], "5");
}

#[test]
fn the_document_of_every_vector_equals_phps_snapshot_text() {
    let vectors: Value = serde_json::from_str(include_str!("fixtures/hashing/vectors.json")).unwrap();

    for (name, case) in vectors.as_object().unwrap() {
        let provider = Provider::from_identifier(case["provider"].as_str().unwrap()).unwrap();
        let media_type = if case["media_type"] == "anime" {
            MediaType::Anime
        } else {
            MediaType::Manga
        };
        let entries = case["entries"]
            .as_array()
            .unwrap()
            .iter()
            .map(|item| MediaEntry {
                provider_media_id: item["provider_media_id"].as_str().unwrap().to_owned(),
                title: item["title"].as_str().unwrap().to_owned(),
                fields: item["fields"].as_object().unwrap().clone(),
            })
            .collect();
        let list = Arc::new(CanonicalList::build(EntryFormat::new(provider, media_type).unwrap(), entries).unwrap());

        let mut source = source(list);
        source.account_id = "1".into();
        source.version_number = 1;

        assert_eq!(source.document(), case["snapshot"].as_str().unwrap(), "{name}");
    }
}

#[test]
fn an_archive_round_trips_to_the_same_content_hash_and_is_deterministic() {
    let source = source(list(Provider::Anica, MediaType::Anime, &["3", "1", "2"]));

    let archive = source.build_blocking();
    let document: Value = serde_json::from_slice(&decompress(&archive)).unwrap();
    let reread = CanonicalList::from_snapshot(source.list.format, &document).unwrap();

    assert_eq!(reread.content_hash, archive.content_hash);
    assert_eq!(archive.entry_count, 3);
    assert_eq!(archive.size_bytes, archive.bytes.len() as u64);
    assert_eq!(archive.checksum, sha256_hex(&archive.bytes));
    assert_eq!(archive, source.build_blocking());
}

#[test]
fn an_archive_holds_no_credential_or_setting() {
    let text = source(list(Provider::MyAnimeList, MediaType::Anime, &["1"])).document();

    for word in ["token", "secret", "client_id", "password", "APP_KEY"] {
        assert!(!text.contains(word), "{word}");
    }
}

#[laravel::test]
async fn building_off_the_async_runtime_gives_the_same_archive(_app: Application) -> laravel::Result<()> {
    let source = source(list(Provider::MyAnimeList, MediaType::Anime, &["1", "2"]));

    assert_eq!(source.clone().build().await?, source.build_blocking());

    Ok(())
}

#[test]
fn locations_follow_the_archive_layout() {
    let connection: Uuid = uuid();
    let created = timestamp("2026-11-27T03:00:00Z");

    let anime = ArchiveLocation::new("anica", &connection, MediaType::Anime, created, 3).unwrap();
    assert_eq!(
        anime.path(),
        format!("anica/{connection}/2026/11/20261127T030000Z-v0003.json.gz")
    );
    assert_eq!(anime.directory(), format!("anica/{connection}"));

    let manga = ArchiveLocation::new("mal", &connection, MediaType::Manga, created, 12345).unwrap();
    assert_eq!(
        manga.path(),
        format!("mal/{connection}/manga/2026/11/20261127T030000Z-v12345.json.gz")
    );

    let staged = manga.temporary_path();
    assert!(staged.starts_with(&format!("mal/{connection}/manga/tmp/")) && staged.ends_with(".part"));
    assert_ne!(staged, manga.temporary_path());
}

#[test]
fn date_folders_are_utc() {
    let late = ArchiveLocation::new("mal", &uuid(), MediaType::Anime, timestamp("2026-12-31T23:59:59Z"), 1).unwrap();
    let offset = ArchiveLocation::new(
        "mal",
        &uuid(),
        MediaType::Anime,
        timestamp("2027-01-01T01:30:00+02:00"),
        1,
    )
    .unwrap();

    assert!(late.path().contains("/2026/12/20261231T235959Z-v0001"));
    assert!(offset.path().contains("/2026/12/20261231T233000Z-v0001"));
}

#[test]
fn provider_segments_must_be_safe_directory_names() {
    for good in ["anica", "mal", "a1", "my_provider-2"] {
        assert!(
            ArchiveLocation::new(good, &uuid(), MediaType::Anime, timestamp("2026-01-01T00:00:00Z"), 1).is_ok(),
            "{good}"
        );
    }

    for bad in ["", "-x", "_x", "A", "a/b", "..", "a.b", "a b", "é"] {
        assert_eq!(
            ArchiveLocation::new(bad, &uuid(), MediaType::Anime, timestamp("2026-01-01T00:00:00Z"), 1).unwrap_err(),
            ArchiveError::InvalidProvider,
            "{bad:?}"
        );
    }
}

async fn files(disk: &storage::FakeDisk) -> Vec<String> {
    let mut files: Vec<String> = disk.all_files("").try_collect().await.unwrap();
    files.sort();
    files
}

#[laravel::test]
async fn a_written_archive_sits_at_its_path_with_nothing_left_in_tmp(_app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let writer = ArchiveWriter::backups()?;
    let archive = source(list(Provider::Anica, MediaType::Anime, &["1", "2"]))
        .build()
        .await?;
    let location = location("anica", MediaType::Anime, 1);

    writer.write(&location, &archive).await.unwrap();

    assert_eq!(files(&disk).await, [location.path()]);
    disk.assert_contents(location.path(), &archive.bytes).await;
    assert_eq!(sha256_hex(&disk.get(location.path()).await?), archive.checksum);

    Ok(())
}

#[laravel::test]
async fn an_existing_archive_is_never_overwritten(_app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let writer = ArchiveWriter::backups()?;
    let archive = source(list(Provider::Anica, MediaType::Anime, &["1"])).build().await?;
    let location = location("anica", MediaType::Anime, 1);
    disk.put(location.path(), "the only copy").await?;

    let error = writer.write(&location, &archive).await.unwrap_err();

    assert_eq!(error, ArchiveError::AlreadyExists);
    assert_eq!(
        error.to_string(),
        "An archive file already exists at this path and is never overwritten."
    );
    disk.assert_contents(location.path(), "the only copy").await;
    assert_eq!(files(&disk).await, [location.path()]);

    Ok(())
}

#[laravel::test]
async fn a_verification_mismatch_discards_the_file_and_leaves_no_part_behind(_app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let writer = ArchiveWriter::backups()?;
    let mut archive = source(list(Provider::Anica, MediaType::Anime, &["1"])).build().await?;
    let location = location("anica", MediaType::Anime, 1);

    let wrong_checksum = BuiltArchive {
        checksum: "0".repeat(64),
        ..archive.clone()
    };
    let error = writer.write(&location, &wrong_checksum).await.unwrap_err();
    assert_eq!(error, ArchiveError::NotWrittenIntact);
    assert_eq!(
        error.to_string(),
        "The stored snapshot does not match what was written, so it was discarded."
    );

    archive.size_bytes += 1;
    assert_eq!(
        writer.write(&location, &archive).await.unwrap_err(),
        ArchiveError::NotWrittenIntact
    );

    assert!(files(&disk).await.is_empty(), "no final file and no .part");

    Ok(())
}

#[laravel::test]
async fn manga_archives_are_written_under_the_manga_directory(_app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let writer = ArchiveWriter::backups()?;
    let archive = source(list(Provider::MyAnimeList, MediaType::Manga, &["1"]))
        .build()
        .await?;
    let location = location("mal", MediaType::Manga, 2);

    writer.write(&location, &archive).await.unwrap();

    assert!(location.path().contains("/manga/2026/11/"));
    disk.assert_exists(location.path()).await;

    Ok(())
}

#[laravel::test]
async fn archive_files_and_directories_are_owner_only(app: Application) -> laravel::Result<()> {
    let writer = ArchiveWriter::backups()?;
    let provider = format!("archive-test-{}", process::id());
    let archive = source(list(Provider::Anica, MediaType::Anime, &["1"])).build().await?;
    let location = location(&provider, MediaType::Anime, 1);

    writer.write(&location, &archive).await.unwrap();

    let root = app.config().app.storage_path("lists");
    let mode = |path: &std::path::Path| fs::metadata(path).unwrap().permissions().mode() & 0o777;
    let mut directory = root.clone();
    let mut modes = vec![mode(&directory)];
    for segment in location.path().split('/') {
        directory = directory.join(segment);
        modes.push(mode(&directory));
    }
    let tmp = mode(&root.join(location.directory()).join("tmp"));
    storage::disk("backups")?.delete_directory(&provider).await?;

    let (file, directories) = modes.split_last().unwrap();
    assert_eq!(*file, 0o600);
    assert!(directories.iter().all(|mode| *mode == 0o700), "{directories:?}");
    assert_eq!(tmp, 0o700);

    Ok(())
}

async fn stored(disk: &storage::FakeDisk, bytes: &[u8]) -> (String, u64, String) {
    let path = "mal/c/2026/11/archive.json.gz".to_owned();
    disk.put(&path, bytes).await.unwrap();

    (path, bytes.len() as u64, sha256_hex(bytes))
}

#[laravel::test]
async fn a_verified_archive_reads_back_as_bytes_text_and_document(_app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let reader = ArchiveReader::backups()?;
    let source = source(list(Provider::MyAnimeList, MediaType::Anime, &["1", "2"]));
    let archive = source.clone().build().await?;
    let (path, size, checksum) = stored(&disk, &archive.bytes).await;

    assert_eq!(
        reader.read(&path, size, &checksum).await.unwrap().as_ref(),
        archive.bytes.as_slice()
    );
    assert_eq!(
        reader.read_json(&path, size, &checksum).await.unwrap(),
        source.document().as_bytes()
    );

    let document = reader
        .read_document(&path, size, &checksum, MediaType::Anime)
        .await
        .unwrap();
    assert_eq!(document["entry_count"], 2);

    Ok(())
}

#[laravel::test]
async fn a_missing_file_is_distinguished_from_an_unusable_one(_app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let reader = ArchiveReader::backups()?;

    let missing = reader
        .read("mal/c/gone.json.gz", 10, &"0".repeat(64))
        .await
        .unwrap_err();
    assert_eq!(missing, ArchiveError::Missing);
    assert!(missing.is_missing());
    assert_eq!(missing.to_string(), "The snapshot file is missing from the archive.");

    let (path, size, checksum) = stored(&disk, b"some bytes").await;
    let corrupt = reader.read(&path, size, &"f".repeat(64)).await.unwrap_err();
    assert_eq!(corrupt, ArchiveError::ChecksumMismatch);
    assert!(!corrupt.is_missing());
    assert_eq!(
        corrupt.to_string(),
        "The snapshot file does not match its recorded checksum, so it was not used."
    );
    assert!(reader.read(&path, size, &checksum).await.is_ok());

    Ok(())
}

#[laravel::test]
async fn a_changed_size_or_a_flipped_byte_is_a_checksum_mismatch(_app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let reader = ArchiveReader::backups()?;
    let archive = source(list(Provider::MyAnimeList, MediaType::Anime, &["1"]))
        .build()
        .await?;
    let (path, size, checksum) = stored(&disk, &archive.bytes).await;

    for (claimed_size, claimed_sum) in [(size + 1, checksum.clone()), (size - 1, checksum.clone())] {
        assert_eq!(
            reader.read(&path, claimed_size, &claimed_sum).await.unwrap_err(),
            ArchiveError::ChecksumMismatch
        );
    }

    let mut flipped = archive.bytes.clone();
    flipped[20] ^= 0xff;
    disk.put(&path, flipped.as_slice()).await?;
    assert_eq!(
        reader.read(&path, size, &checksum).await.unwrap_err(),
        ArchiveError::ChecksumMismatch
    );

    Ok(())
}

#[laravel::test]
async fn a_file_with_a_matching_checksum_can_still_be_unusable(_app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let reader = ArchiveReader::backups()?;
    let archive = source(list(Provider::MyAnimeList, MediaType::Anime, &["1"]))
        .build()
        .await?;

    let (path, size, checksum) = stored(&disk, b"not gzip at all").await;
    let error = reader.read_json(&path, size, &checksum).await.unwrap_err();
    assert_eq!(error, ArchiveError::NotDecompressible);
    assert_eq!(error.to_string(), "The snapshot file could not be decompressed.");

    let mut truncated = archive.bytes.clone();
    truncated.truncate(truncated.len() - 12);
    let (path, size, checksum) = stored(&disk, &truncated).await;
    assert_eq!(
        reader.read_json(&path, size, &checksum).await.unwrap_err(),
        ArchiveError::NotDecompressible
    );

    let mut bad_trailer = archive.bytes.clone();
    let last = bad_trailer.len() - 1;
    bad_trailer[last] ^= 0xff;
    let (path, size, checksum) = stored(&disk, &bad_trailer).await;
    assert_eq!(
        reader.read_json(&path, size, &checksum).await.unwrap_err(),
        ArchiveError::NotDecompressible
    );

    Ok(())
}

#[laravel::test]
async fn documents_that_are_not_schema_three_snapshots_of_the_media_type_are_rejected(
    _app: Application,
) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let reader = ArchiveReader::backups()?;
    let archive = source(list(Provider::MyAnimeList, MediaType::Anime, &["1"]))
        .build()
        .await?;
    let (path, size, checksum) = stored(&disk, &archive.bytes).await;

    let unsupported = reader
        .read_document(&path, size, &checksum, MediaType::Manga)
        .await
        .unwrap_err();
    assert_eq!(unsupported, ArchiveError::Unsupported);
    assert_eq!(
        unsupported.to_string(),
        "The snapshot file is not a snapshot this version of the application understands."
    );

    for document in [
        r#"{"schema_version":2,"animelist":[]}"#,
        r#"{"schema_version":3,"animelist":"x"}"#,
        r#"[1,2]"#,
    ] {
        let gz = app_gzip(document);
        let (path, size, checksum) = stored(&disk, &gz).await;
        assert_eq!(
            reader
                .read_document(&path, size, &checksum, MediaType::Anime)
                .await
                .unwrap_err(),
            ArchiveError::Unsupported,
            "{document}"
        );
    }

    let gz = app_gzip("{ not json");
    let (path, size, checksum) = stored(&disk, &gz).await;
    assert_eq!(
        reader
            .read_document(&path, size, &checksum, MediaType::Anime)
            .await
            .unwrap_err(),
        ArchiveError::NotAList
    );

    Ok(())
}

fn app_gzip(text: &str) -> Vec<u8> {
    gzip::compress(text.as_bytes())
}

/// Archives written by other tools stay readable: one with no name or time, one with a name and a time.
#[laravel::test]
async fn gzip_files_from_other_writers_are_readable(_app: Application) -> laravel::Result<()> {
    let disk = storage::fake("backups")?;
    let reader = ArchiveReader::backups()?;
    let expected = include_bytes!("fixtures/archive/plain.json");

    for fixture in [
        include_bytes!("fixtures/archive/external.json.gz").as_slice(),
        include_bytes!("fixtures/archive/named.json.gz").as_slice(),
    ] {
        let (path, size, checksum) = stored(&disk, fixture).await;

        assert_eq!(reader.read_json(&path, size, &checksum).await.unwrap(), expected);
    }

    Ok(())
}
