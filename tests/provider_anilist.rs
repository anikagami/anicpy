use std::time::{Duration, Instant};

use app::services::canonical::MediaEntry;
use app::services::providers::{ProviderCredentials, fetch_list_paced};
use app::support::{MediaType, Provider, ProviderError};
use laravel::http::client;
use laravel::rate_limit::Limit;
use laravel::testing::prelude::*;
use serde_json::{Value, json};

type Break = fn(&mut Value);

fn credentials() -> ProviderCredentials {
    ProviderCredentials::new("secret-token")
}

fn viewer() -> Value {
    json!({ "data": { "Viewer": { "id": 7, "name": "demo" } } })
}

fn anime(id: u64) -> Value {
    json!({
        "status": "CURRENT", "score": 85, "progress": 3, "repeat": 0, "priority": 0, "private": false,
        "hiddenFromStatusLists": false, "advancedScores": { "Story": 90, "Visuals": 0 }, "notes": "n",
        "createdAt": 1_696_075_200, "updatedAt": 1_704_443_400,
        "startedAt": { "year": 2023, "month": 9, "day": null }, "completedAt": { "year": null, "month": null, "day": null },
        "media": {
            "id": id, "idMal": id + 1000,
            "title": { "romaji": format!("Romaji {id}"), "english": null, "native": "ネイティブ" },
            "synonyms": ["S"], "format": "TV", "isAdult": false, "episodes": 12
        }
    })
}

fn manga(id: u64) -> Value {
    json!({
        "status": "PAUSED", "score": 0, "progress": 14, "progressVolumes": 2, "repeat": 1, "priority": 2, "private": true,
        "hiddenFromStatusLists": true, "customLists": { "Favourites": true, "Skipped": false }, "advancedScores": {},
        "notes": null, "createdAt": 0, "updatedAt": 86_400,
        "startedAt": null, "completedAt": null,
        "media": { "id": id, "idMal": null, "title": { "romaji": null, "english": "English", "native": null }, "synonyms": [], "format": "MANGA", "isAdult": true, "chapters": null, "volumes": 10 }
    })
}

fn chunk(entry_lists: Vec<Vec<Value>>, has_next: bool) -> Value {
    let lists: Vec<_> = entry_lists
        .into_iter()
        .map(|entries| json!({ "entries": entries }))
        .collect();

    json!({ "data": { "MediaListCollection": { "hasNextChunk": has_next, "lists": lists } } })
}

async fn list(media_type: MediaType) -> Result<Vec<MediaEntry>, ProviderError> {
    Provider::AniList.fetch_list(&credentials(), media_type).await
}

fn message(error: ProviderError) -> String {
    error.to_string()
}

fn request_json(request: &client::Request) -> Value {
    request.json().unwrap()
}

#[laravel::test]
async fn a_large_list_is_read_in_chunks_until_there_is_no_next_one(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(
        "graphql.anilist.co*",
        client::sequence()
            .push(viewer())
            .push(chunk(vec![(1..=500).map(anime).collect()], true))
            .push(chunk(vec![(501..=1000).map(anime).collect()], true))
            .push(chunk(vec![(1001..=1200).map(anime).collect()], false)),
    );

    let entries = list(MediaType::Anime).await.unwrap();

    assert_eq!(entries.len(), 1200);
    http.assert_sent_count(4);

    let requests = http.sent();
    assert_eq!(request_json(&requests[0])["query"], "query { Viewer { id name } }");
    for (position, chunk) in [1, 2, 3].into_iter().enumerate() {
        let body = request_json(&requests[position + 1]);

        assert_eq!(
            body["variables"],
            json!({ "userId": 7, "type": "ANIME", "chunk": chunk, "perChunk": 500 })
        );
        assert!(requests[position + 1].has_header("authorization", "Bearer secret-token"));
        assert!(requests[position + 1].url().starts_with("https://graphql.anilist.co"));
    }

    Ok(())
}

#[laravel::test]
async fn scores_are_always_requested_on_the_hundred_point_scale(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(
        "graphql.anilist.co*",
        client::sequence()
            .push(viewer())
            .push(chunk(vec![], false))
            .push(viewer())
            .push(chunk(vec![], false)),
    );

    list(MediaType::Anime).await.unwrap();
    list(MediaType::Manga).await.unwrap();

    let queries: Vec<String> = http
        .sent()
        .iter()
        .map(|request| request_json(request)["query"].as_str().unwrap().to_owned())
        .collect();

    assert!(queries[1].contains("score(format: POINT_100)") && queries[1].contains("episodes"));
    assert!(!queries[1].contains("progressVolumes") && !queries[1].contains("customLists"));
    assert!(queries[3].contains("score(format: POINT_100)") && queries[3].contains("progressVolumes"));
    assert!(queries[3].contains("customLists") && queries[3].contains("chapters volumes"));
    assert_eq!(request_json(&http.sent()[3])["variables"]["type"], "MANGA");

    Ok(())
}

#[laravel::test]
async fn an_account_with_no_lists_is_a_valid_empty_list(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(
        "graphql.anilist.co*",
        client::sequence().push(viewer()).push(chunk(vec![], false)),
    );

    assert!(list(MediaType::Anime).await.unwrap().is_empty());

    Ok(())
}

#[laravel::test]
async fn an_entry_in_several_lists_is_merged_when_identical(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(
        "graphql.anilist.co*",
        client::sequence()
            .push(viewer())
            .push(chunk(vec![vec![anime(1), anime(2)], vec![anime(2)]], false)),
    );

    let entries = list(MediaType::Anime).await.unwrap();

    assert_eq!(
        entries.iter().map(|e| e.provider_media_id.as_str()).collect::<Vec<_>>(),
        ["1", "2"]
    );

    Ok(())
}

#[laravel::test]
async fn an_entry_that_differs_between_lists_fails_the_whole_list(_app: Application) -> laravel::Result<()> {
    let mut changed = anime(2);
    changed["progress"] = json!(9);
    let _http = client::fake().with(
        "graphql.anilist.co*",
        client::sequence()
            .push(viewer())
            .push(chunk(vec![vec![anime(2)], vec![changed]], false)),
    );

    assert_eq!(
        message(list(MediaType::Anime).await.unwrap_err()),
        "AniList returned an incomplete or inconsistent list: an anime appears more than once with different details."
    );

    let _http = client::fake().with(
        "graphql.anilist.co*",
        client::sequence().push(viewer()).push(chunk(
            vec![
                vec![manga(2)],
                vec![{
                    let mut other = manga(2);
                    other["notes"] = json!("different");
                    other
                }],
            ],
            false,
        )),
    );

    assert!(
        message(list(MediaType::Manga).await.unwrap_err())
            .ends_with("a manga appears more than once with different details.")
    );

    Ok(())
}

#[laravel::test]
async fn more_than_four_hundred_chunks_is_refused(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with("graphql.anilist.co*", |request: &client::Request| -> Value {
        let body = request_json(request);

        if body["query"].as_str().unwrap().contains("Viewer") {
            viewer()
        } else {
            chunk(vec![vec![]], true)
        }
    });

    // The shared bucket would make 400 real requests wait; this test is about the cap.
    let error = fetch_list_paced(&credentials(), MediaType::Anime, Limit::per_second(100_000))
        .await
        .unwrap_err();

    assert_eq!(
        message(error),
        "AniList returned an incomplete or inconsistent list: there are more chunks than a backup will read."
    );

    Ok(())
}

#[laravel::test]
async fn chunks_that_cannot_be_read_are_rejected(_app: Application) -> laravel::Result<()> {
    for body in [
        json!({ "data": { "MediaListCollection": { "lists": [] } } }),
        json!({ "data": { "MediaListCollection": { "hasNextChunk": "no", "lists": [] } } }),
        json!({ "data": { "MediaListCollection": { "hasNextChunk": false, "lists": {} } } }),
        json!({ "data": { "MediaListCollection": { "hasNextChunk": false, "lists": [{ "entries": "x" }] } } }),
        json!({ "data": { "MediaListCollection": null } }),
    ] {
        let _http = client::fake().with("graphql.anilist.co*", client::sequence().push(viewer()).push(body));

        assert_eq!(
            message(list(MediaType::Anime).await.unwrap_err()),
            "AniList returned a list chunk that could not be read."
        );
    }

    Ok(())
}

#[laravel::test]
async fn titles_dates_and_timestamps_are_mapped(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(
        "graphql.anilist.co*",
        client::sequence()
            .push(viewer())
            .push(chunk(vec![vec![anime(5)]], false)),
    );

    let entry = list(MediaType::Anime).await.unwrap().remove(0);

    assert_eq!(entry.provider_media_id, "5");
    assert_eq!(entry.title, "Romaji 5");
    assert_eq!(
        entry.fields["titles"],
        json!({ "romaji": "Romaji 5", "english": null, "native": "ネイティブ" })
    );
    assert!(!entry.fields.contains_key("title"));
    assert_eq!(entry.fields["startedAt"], "2023-09");
    assert_eq!(entry.fields["completedAt"], Value::Null);
    assert_eq!(entry.fields["createdAt"], "2023-09-30T12:00:00+00:00");
    assert_eq!(entry.fields["updatedAt"], "2024-01-05T08:30:00+00:00");

    Ok(())
}

#[laravel::test]
async fn titles_fall_back_from_romaji_to_english_to_native_to_the_id(_app: Application) -> laravel::Result<()> {
    let titled = |romaji: Value, english: Value, native: Value| {
        let mut entry = anime(1);
        entry["media"]["title"] = json!({ "romaji": romaji, "english": english, "native": native });
        entry
    };
    let entries = vec![
        titled(json!(" "), json!("English"), json!("Native")),
        titled(json!(null), json!(null), json!("Native")),
        {
            let mut entry = titled(json!(null), json!(null), json!(null));
            entry["media"]["id"] = json!(2);
            entry
        },
    ];
    let _http = client::fake().with(
        "graphql.anilist.co*",
        client::sequence()
            .push(viewer())
            .push(chunk(vec![entries.clone()[..1].to_vec(), entries[2..].to_vec()], false)),
    );
    let titles: Vec<_> = list(MediaType::Anime)
        .await
        .unwrap()
        .into_iter()
        .map(|entry| entry.title)
        .collect();
    assert_eq!(titles, ["English", "2"]);

    let _http = client::fake().with(
        "graphql.anilist.co*",
        client::sequence()
            .push(viewer())
            .push(chunk(vec![entries[1..2].to_vec()], false)),
    );
    assert_eq!(list(MediaType::Anime).await.unwrap()[0].title, "Native");

    Ok(())
}

#[laravel::test]
async fn zero_scores_and_zero_advanced_scores_are_stored_as_null_and_dropped(_app: Application) -> laravel::Result<()> {
    let mut entry = anime(1);
    entry["score"] = json!(0);
    entry["advancedScores"] = json!({ "Story": 0, "Art": 0.0 });
    let _http = client::fake().with(
        "graphql.anilist.co*",
        client::sequence()
            .push(viewer())
            .push(chunk(vec![vec![entry, anime(2)]], false)),
    );

    let entries = list(MediaType::Anime).await.unwrap();
    let format = Provider::AniList.entry_format(MediaType::Anime).unwrap();
    let zero = format.normalize(&entries[0].fields).unwrap();
    let scored = format.normalize(&entries[1].fields).unwrap();

    assert_eq!(
        (zero["score"].clone(), zero["advancedScores"].clone()),
        (Value::Null, Value::Null)
    );
    assert_eq!(scored["score"], 85.0);
    assert_eq!(scored["advancedScores"], json!({ "Story": 90.0 }));

    Ok(())
}

#[laravel::test]
async fn manga_custom_lists_and_volume_progress_are_kept(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(
        "graphql.anilist.co*",
        client::sequence()
            .push(viewer())
            .push(chunk(vec![vec![manga(3)]], false)),
    );

    let entry = list(MediaType::Manga).await.unwrap().remove(0);
    let record = Provider::AniList
        .entry_format(MediaType::Manga)
        .unwrap()
        .normalize(&entry.fields)
        .unwrap();

    assert_eq!(entry.title, "English");
    assert_eq!(record["customLists"], json!(["Favourites"]));
    assert_eq!(record["progressVolumes"], 2);
    assert_eq!(record["createdAt"], "1970-01-01T00:00:00+00:00");

    Ok(())
}

#[laravel::test]
async fn badly_shaped_entries_are_rejected_as_a_whole(_app: Application) -> laravel::Result<()> {
    let cases: [(&str, Break); 8] = [
        ("media", |entry| entry["media"] = json!("x")),
        ("media.id", |entry| entry["media"]["id"] = json!(0)),
        ("media.title", |entry| entry["media"]["title"] = json!("x")),
        ("score", |entry| entry["score"] = json!(101)),
        ("progress", |entry| entry["progress"] = json!(-1)),
        ("startedAt", |entry| {
            entry["startedAt"] = json!({ "year": null, "month": 5, "day": null })
        }),
        ("completedAt", |entry| {
            entry["completedAt"] = json!({ "year": 2023, "month": 2, "day": 30 })
        }),
        ("createdAt", |entry| entry["createdAt"] = json!("yesterday")),
    ];

    for (field, break_it) in cases {
        let mut entry = anime(1);
        break_it(&mut entry);
        let _http = client::fake().with(
            "graphql.anilist.co*",
            client::sequence().push(viewer()).push(chunk(vec![vec![entry]], false)),
        );

        assert_eq!(
            message(list(MediaType::Anime).await.unwrap_err()),
            format!("AniList returned a list entry with an invalid {field}."),
            "{field}"
        );
    }

    Ok(())
}

#[laravel::test]
async fn the_viewer_is_the_account(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(
        "graphql.anilist.co*",
        json!({ "data": { "Viewer": { "id": 7, "name": " demo " } } }),
    );

    let account = Provider::AniList.fetch_account(&credentials()).await.unwrap();

    assert_eq!((account.id.as_str(), account.username.as_str()), ("7", "demo"));

    let _http = client::fake().with("graphql.anilist.co*", json!({ "data": { "Viewer": null } }));
    let error = Provider::AniList.fetch_account(&credentials()).await.unwrap_err();
    assert_eq!(message(error.clone()), "AniList did not recognize the access token.");
    assert!(error.requires_reauthorization());

    for viewer in [
        json!({ "id": 0, "name": "demo" }),
        json!({ "id": 7, "name": "" }),
        json!({ "id": "7", "name": "demo" }),
    ] {
        let _http = client::fake().with("graphql.anilist.co*", json!({ "data": { "Viewer": viewer } }));

        assert_eq!(
            message(Provider::AniList.fetch_account(&credentials()).await.unwrap_err()),
            "AniList returned a profile without an account ID and name."
        );
    }

    Ok(())
}

async fn account_error() -> ProviderError {
    Provider::AniList.fetch_account(&credentials()).await.unwrap_err()
}

#[laravel::test]
async fn graphql_errors_and_statuses_map_to_the_documented_messages(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(
        "graphql.anilist.co*",
        client::response().status(401).json(json!({ "errors": [] })),
    );
    let rejected = account_error().await;
    assert_eq!(message(rejected.clone()), "AniList rejected the access token.");
    assert!(rejected.requires_reauthorization());

    for errors in [
        json!([{ "message": "Something", "status": 401 }]),
        json!([{ "message": "Invalid token" }]),
        json!([{ "message": "Unauthorized." }]),
    ] {
        for status in [200, 400] {
            let http = client::fake().with(
                "graphql.anilist.co*",
                client::response()
                    .status(status)
                    .json(json!({ "errors": errors, "data": null })),
            );

            assert!(account_error().await.requires_reauthorization(), "{errors} {status}");
            http.assert_sent_count(1);
        }
    }

    let _http = client::fake().with(
        "graphql.anilist.co*",
        json!({ "errors": [{ "message": "secret internal detail" }], "data": { "Viewer": null } }),
    );
    let error = account_error().await;
    assert_eq!(message(error.clone()), "AniList reported an error for the request.");
    assert!(!error.requires_reauthorization());

    let _http = client::fake().with("graphql.anilist.co*", json!({ "data": "x" }));
    assert_eq!(
        message(account_error().await),
        "AniList returned a response that could not be read."
    );

    let _http = client::fake().with("graphql.anilist.co*", json!({ "nothing": true }));
    assert_eq!(
        message(account_error().await),
        "AniList returned a response that could not be read."
    );

    let _http = client::fake().with(
        "graphql.anilist.co*",
        client::response()
            .status(400)
            .json(json!({ "errors": [{ "message": "bad" }] })),
    );
    assert_eq!(message(account_error().await), "AniList responded with HTTP 400.");

    let _http = client::fake().with("graphql.anilist.co*", client::failed_connection());
    assert_eq!(message(account_error().await), "AniList could not be reached.");

    Ok(())
}

#[laravel::test]
async fn network_failures_and_server_errors_are_tried_three_times_in_all(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with("graphql.anilist.co*", 502);
    assert_eq!(message(account_error().await), "AniList responded with HTTP 502.");
    http.assert_sent_count(3);

    let http = client::fake().with("graphql.anilist.co*", client::failed_connection());
    assert_eq!(message(account_error().await), "AniList could not be reached.");
    http.assert_sent_count(3);

    let http = client::fake().with(
        "graphql.anilist.co*",
        client::sequence()
            .push(client::failed_connection())
            .push(500)
            .push(viewer()),
    );
    assert!(Provider::AniList.fetch_account(&credentials()).await.is_ok());
    http.assert_sent_count(3);

    Ok(())
}

#[laravel::test]
async fn a_rejected_token_and_other_errors_are_never_retried(_app: Application) -> laravel::Result<()> {
    for status in [401, 400, 404] {
        let http = client::fake().with("graphql.anilist.co*", status);

        assert!(Provider::AniList.fetch_account(&credentials()).await.is_err());
        http.assert_sent_count(1);
    }

    Ok(())
}

#[laravel::test]
async fn a_429_with_a_short_retry_after_is_waited_out_once(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(
        "graphql.anilist.co*",
        client::sequence()
            .push(client::response().status(429).header("retry-after", "60"))
            .push(viewer()),
    );

    assert!(Provider::AniList.fetch_account(&credentials()).await.is_ok());
    http.assert_sent_count(2);

    let http = client::fake().with(
        "graphql.anilist.co*",
        client::response().status(429).header("retry-after", "30"),
    );
    assert_eq!(
        message(account_error().await),
        "AniList is limiting the rate of requests. Try again in a minute."
    );
    http.assert_sent_count(3);

    Ok(())
}

#[laravel::test]
async fn a_retry_after_over_ninety_seconds_fails_at_once(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(
        "graphql.anilist.co*",
        client::response().status(429).header("retry-after", "120"),
    );

    assert_eq!(
        message(account_error().await),
        "AniList is limiting the rate of requests and asked for a longer wait than a backup holds for. Try again later."
    );
    http.assert_sent_count(1);

    Ok(())
}

#[laravel::test]
async fn concurrent_retrievals_share_one_request_bucket(_app: Application) -> laravel::Result<()> {
    // Each retrieval makes a viewer request and three chunk requests: eight in all, through a bucket that
    // holds five and refills five a second, so the last three have to wait for tokens.
    let http = client::fake().with("graphql.anilist.co*", |request: &client::Request| {
        let body = request_json(request);

        if body["query"].as_str().unwrap().contains("Viewer") {
            return viewer();
        }

        let next = body["variables"]["chunk"].as_u64().unwrap() < 3;
        chunk(vec![vec![anime(body["variables"]["chunk"].as_u64().unwrap())]], next)
    });

    let started = Instant::now();
    let credentials = credentials();
    let (first, second) = laravel::task::join!(
        fetch_list_paced(&credentials, MediaType::Anime, Limit::per_second(5)),
        fetch_list_paced(&credentials, MediaType::Anime, Limit::per_second(5)),
    );

    assert_eq!((first.unwrap().len(), second.unwrap().len()), (3, 3));
    http.assert_sent_count(8);
    assert!(
        started.elapsed() >= Duration::from_millis(400),
        "eight requests through a bucket of five took {:?}",
        started.elapsed()
    );

    Ok(())
}
