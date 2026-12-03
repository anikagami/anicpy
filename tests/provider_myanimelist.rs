use app::services::canonical::{CanonicalList, MediaEntry};
use app::services::providers::ProviderCredentials;
use app::support::{MediaType, Provider, ProviderError};
use laravel::http::client;
use laravel::testing::prelude::*;
use serde_json::{Value, json};

type Break = fn(&mut Value);

fn credentials() -> ProviderCredentials {
    ProviderCredentials::new("secret-token")
}

fn anime(id: u64, status: &str) -> Value {
    json!({
        "node": {
            "id": id,
            "title": format!("Anime {id}"),
            "alternative_titles": { "synonyms": ["Alt"], "en": "English", "ja": "日本語" },
            "media_type": "tv",
            "num_episodes": 12,
            "nsfw": "white"
        },
        "list_status": {
            "status": status,
            "score": 8,
            "num_episodes_watched": 5,
            "is_rewatching": false,
            "start_date": "2017-05",
            "priority": 1,
            "num_times_rewatched": 0,
            "rewatch_value": 3,
            "tags": ["b", "a"],
            "comments": "nice",
            "updated_at": "2026-11-01T10:00:00+00:00"
        }
    })
}

fn manga(id: u64) -> Value {
    json!({
        "node": { "id": id, "title": format!("Manga {id}"), "media_type": "manga", "num_volumes": 10, "num_chapters": 0, "nsfw": "gray" },
        "list_status": {
            "status": "reading", "score": 0, "num_volumes_read": 2, "num_chapters_read": 14, "is_rereading": true,
            "num_times_reread": 1, "priority": 2, "reread_value": 4, "tags": [], "comments": "", "start_date": "2020-01-15"
        }
    })
}

fn page(items: Vec<Value>, next: Option<&str>) -> Value {
    json!({ "data": items, "paging": { "next": next } })
}

fn next_url(offset: u64) -> String {
    format!("https://api.myanimelist.net/v2/users/@me/animelist?offset={offset}&limit=1000&nsfw=true")
}

async fn list(media_type: MediaType) -> Result<Vec<MediaEntry>, ProviderError> {
    Provider::MyAnimeList.fetch_list(&credentials(), media_type).await
}

fn message(error: ProviderError) -> String {
    error.to_string()
}

#[laravel::test]
async fn list_requests_ask_for_everything_and_never_filter_by_status(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(
        "api.myanimelist.net/v2/users/@me/animelist*",
        client::sequence()
            .push(page(vec![anime(1, "completed")], Some(&next_url(1000))))
            .push(page(vec![anime(2, "watching")], None)),
    );

    let entries = list(MediaType::Anime).await.unwrap();

    assert_eq!(entries.len(), 2);
    http.assert_sent_count(2);
    http.assert_sent(|request| {
        let url = request.url();
        url.contains("limit=1000")
            && url.contains("offset=0")
            && url.contains("nsfw=true")
            && url.contains("fields=alternative_titles")
            && url.contains("num_episodes_watched")
            && !url.contains("status=")
            && request.has_header("authorization", "Bearer secret-token")
    });
    http.assert_sent(|request| request.url().contains("offset=1000"));

    Ok(())
}

#[laravel::test]
async fn manga_asks_for_the_manga_fields(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(
        "api.myanimelist.net/v2/users/@me/mangalist*",
        page(vec![manga(1)], None),
    );

    list(MediaType::Manga).await.unwrap();

    http.assert_sent(|request| {
        let url = request.url();
        url.contains("num_volumes%2Cnum_chapters") && url.contains("num_chapters_read") && !url.contains("num_episodes")
    });

    Ok(())
}

#[laravel::test]
async fn a_next_offset_that_does_not_advance_fails_the_backup(_app: Application) -> laravel::Result<()> {
    for offset in [0, 1000] {
        let first = page(vec![anime(1, "a")], Some(&next_url(1000)));
        let second = page(vec![anime(2, "a")], Some(&next_url(offset)));
        let _http = client::fake().with(
            "api.myanimelist.net/v2/users/@me/animelist*",
            client::sequence().push(first).push(second),
        );

        let error = list(MediaType::Anime).await.unwrap_err();

        assert_eq!(
            message(error),
            "MyAnimeList returned an incomplete or inconsistent list: the next page does not start further on."
        );
    }

    Ok(())
}

#[laravel::test]
async fn paging_that_cannot_be_read_is_rejected(_app: Application) -> laravel::Result<()> {
    for next in [
        "https://api.myanimelist.net/v2/x",
        "https://x/?limit=1000",
        "https://x/?offset=abc",
        "https://x/?offset=",
    ] {
        let _http = client::fake().with("api.myanimelist.net/*", page(vec![], Some(next)));

        assert_eq!(
            message(list(MediaType::Anime).await.unwrap_err()),
            "MyAnimeList returned a list page that could not be read.",
            "{next}"
        );
    }

    for body in [
        json!({ "data": [] }),
        json!({ "paging": {} }),
        json!({ "data": {}, "paging": {} }),
        json!({ "data": [], "paging": { "next": 5 } }),
    ] {
        let _http = client::fake().with("api.myanimelist.net/*", body);

        assert_eq!(
            message(list(MediaType::Anime).await.unwrap_err()),
            "MyAnimeList returned a list page that could not be read."
        );
    }

    Ok(())
}

#[laravel::test]
async fn an_empty_first_page_without_a_next_is_a_valid_empty_list(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with("api.myanimelist.net/*", page(vec![], None));

    assert!(list(MediaType::Anime).await.unwrap().is_empty());

    Ok(())
}

#[laravel::test]
async fn more_than_two_hundred_pages_is_refused(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(
        "api.myanimelist.net/v2/users/@me/animelist*",
        |request: &client::Request| {
            let offset: u64 = request
                .url()
                .split("offset=")
                .nth(1)
                .and_then(|rest| rest.split('&').next())
                .and_then(|value| value.parse().ok())
                .unwrap();

            page(vec![anime(offset + 1, "a")], Some(&next_url(offset + 1000)))
        },
    );

    assert_eq!(
        message(list(MediaType::Anime).await.unwrap_err()),
        "MyAnimeList returned an incomplete or inconsistent list: there are more pages than a backup will read."
    );

    Ok(())
}

#[laravel::test]
async fn a_duplicate_media_id_is_refused(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(
        "api.myanimelist.net/v2/users/@me/animelist*",
        page(vec![anime(1, "a"), anime(1, "b")], None),
    );
    assert_eq!(
        message(list(MediaType::Anime).await.unwrap_err()),
        "MyAnimeList returned an incomplete or inconsistent list: an anime appears more than once."
    );

    let _http = client::fake().with(
        "api.myanimelist.net/v2/users/@me/mangalist*",
        page(vec![manga(1), manga(1)], None),
    );
    assert_eq!(
        message(list(MediaType::Manga).await.unwrap_err()),
        "MyAnimeList returned an incomplete or inconsistent list: a manga appears more than once."
    );

    Ok(())
}

#[laravel::test]
async fn zero_score_and_zero_totals_are_stored_as_null_and_dates_as_written(_app: Application) -> laravel::Result<()> {
    let mut entry = anime(1, "completed");
    entry["list_status"]["score"] = json!(0);
    entry["node"]["num_episodes"] = json!(0);
    let _http = client::fake().with("api.myanimelist.net/*", page(vec![entry], None));

    let entry = list(MediaType::Anime).await.unwrap().remove(0);
    let record = Provider::MyAnimeList
        .entry_format(MediaType::Anime)
        .unwrap()
        .normalize(&entry.fields)
        .unwrap();

    assert_eq!(record["score"], Value::Null);
    assert_eq!(record["num_episodes"], Value::Null);
    assert_eq!(record["start_date"], "2017-05");
    assert_eq!(record["tags"], json!(["a", "b"]));
    assert_eq!(entry.title, "Anime 1");

    Ok(())
}

#[laravel::test]
async fn the_order_of_tags_never_creates_a_version(_app: Application) -> laravel::Result<()> {
    let format = Provider::MyAnimeList.entry_format(MediaType::Anime).unwrap();
    let mut hashes = Vec::new();

    for tags in [json!(["x", "y", "z"]), json!(["z", "x", "y"])] {
        let mut entry = anime(1, "completed");
        entry["list_status"]["tags"] = tags;
        let _http = client::fake().with("api.myanimelist.net/*", page(vec![entry], None));

        hashes.push(
            CanonicalList::canonicalize(format, list(MediaType::Anime).await.unwrap())
                .await?
                .content_hash,
        );
    }

    assert_eq!(hashes[0], hashes[1]);

    Ok(())
}

#[laravel::test]
async fn a_manga_entry_maps_to_the_manga_record(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with("api.myanimelist.net/*", page(vec![manga(5)], None));

    let entry = list(MediaType::Manga).await.unwrap().remove(0);
    let record = Provider::MyAnimeList
        .entry_format(MediaType::Manga)
        .unwrap()
        .normalize(&entry.fields)
        .unwrap();

    assert_eq!(record["num_chapters"], Value::Null);
    assert_eq!(record["num_volumes"], 10);
    assert_eq!(record["num_chapters_read"], 14);
    assert_eq!(record["is_rereading"], true);
    assert!(!record.contains_key("num_episodes"));

    Ok(())
}

#[laravel::test]
async fn badly_shaped_entries_are_rejected_as_a_whole(_app: Application) -> laravel::Result<()> {
    let cases: [(&str, Break); 7] = [
        ("entry", |item| item["list_status"] = json!("x")),
        ("id", |item| item["node"]["id"] = json!(true)),
        ("score", |item| item["list_status"]["score"] = json!(11)),
        ("num_episodes_watched", |item| {
            item["list_status"]["num_episodes_watched"] = json!(-1)
        }),
        ("start_date", |item| {
            item["list_status"]["start_date"] = json!("2017-13")
        }),
        ("tags", |item| item["list_status"]["tags"] = json!([1])),
        ("alternative_titles", |item| {
            item["node"]["alternative_titles"] = json!("x")
        }),
    ];

    for (field, break_it) in cases {
        let mut entry = anime(1, "a");
        break_it(&mut entry);
        let _http = client::fake().with("api.myanimelist.net/*", page(vec![entry], None));

        assert_eq!(
            message(list(MediaType::Anime).await.unwrap_err()),
            format!("MyAnimeList returned a list entry with an invalid {field}."),
            "{field}"
        );
    }

    Ok(())
}

#[laravel::test]
async fn the_account_is_the_integer_id_and_the_trimmed_name(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(
        "api.myanimelist.net/v2/users/@me",
        json!({ "id": 99, "name": " demo " }),
    );

    let account = Provider::MyAnimeList.fetch_account(&credentials()).await.unwrap();

    assert_eq!((account.id.as_str(), account.username.as_str()), ("99", "demo"));
    http.assert_sent(|request| request.url() == "https://api.myanimelist.net/v2/users/@me");

    for body in [
        json!({ "id": "99", "name": "demo" }),
        json!({ "id": 99, "name": " " }),
        json!({ "name": "demo" }),
    ] {
        let _http = client::fake().with("api.myanimelist.net/*", body);

        assert_eq!(
            message(Provider::MyAnimeList.fetch_account(&credentials()).await.unwrap_err()),
            "MyAnimeList returned a profile without an account ID and name."
        );
    }

    Ok(())
}

#[laravel::test]
async fn failures_map_to_the_documented_messages(_app: Application) -> laravel::Result<()> {
    let fetch = || async { Provider::MyAnimeList.fetch_account(&credentials()).await.unwrap_err() };

    let _http = client::fake().with("api.myanimelist.net/*", 401);
    let rejected = fetch().await;
    assert_eq!(message(rejected.clone()), "MyAnimeList rejected the access token.");
    assert!(rejected.requires_reauthorization());

    let http = client::fake().with("api.myanimelist.net/*", 403);
    assert_eq!(message(fetch().await), "MyAnimeList responded with HTTP 403.");
    http.assert_sent_count(1);

    let _http = client::fake().with("api.myanimelist.net/*", client::failed_connection());
    assert_eq!(message(fetch().await), "MyAnimeList could not be reached.");

    let _http = client::fake().with("api.myanimelist.net/*", json!([1]));
    assert_eq!(
        message(fetch().await),
        "MyAnimeList returned a response that could not be read."
    );

    Ok(())
}

#[laravel::test]
async fn a_429_or_server_error_is_retried_and_then_succeeds(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(
        "api.myanimelist.net/v2/users/@me",
        client::sequence()
            .push(client::response().status(429).header("retry-after", "3"))
            .push(503)
            .push(json!({ "id": 1, "name": "demo" })),
    );

    assert_eq!(
        Provider::MyAnimeList.fetch_account(&credentials()).await.unwrap().id,
        "1"
    );
    http.assert_sent_count(3);

    let http = client::fake().with(
        "api.myanimelist.net/v2/users/@me",
        client::sequence()
            .push(client::failed_connection())
            .push(json!({ "id": 1, "name": "demo" })),
    );
    assert!(Provider::MyAnimeList.fetch_account(&credentials()).await.is_ok());
    http.assert_sent_count(2);

    let http = client::fake().with("api.myanimelist.net/v2/users/@me", 429);
    assert_eq!(
        message(Provider::MyAnimeList.fetch_account(&credentials()).await.unwrap_err()),
        "MyAnimeList responded with HTTP 429."
    );
    http.assert_sent_count(3);

    Ok(())
}

#[laravel::test]
async fn a_rejected_token_or_client_error_is_not_retried(_app: Application) -> laravel::Result<()> {
    for status in [401, 404] {
        let http = client::fake().with("api.myanimelist.net/*", status);

        assert!(Provider::MyAnimeList.fetch_account(&credentials()).await.is_err());
        http.assert_sent_count(1);
    }

    Ok(())
}
