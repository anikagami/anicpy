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

fn item(id: u64, watched: i64) -> Value {
    json!({
        "status": "watching",
        "watched_episodes": watched,
        "started_watching_on": "2026-11-01",
        "completed_watching_on": null,
        "watched_episode_numbers": [3, 1, 2],
        "note": { "body": "Rewatching", "updated_at": "2026-11-27T08:53:35.578000Z" },
        "reminder": { "remind_at": "2026-12-01T09:00:00.000000Z", "when_finished": false },
        "anime": {
            "id": id,
            "title": { "ro": format!("Anime {id}"), "en": format!("English {id}"), "jp": null },
            "type": "tv",
            "status": "finished",
            "is_nsfw": false,
            "external_ids": { "anilist": id, "myanimelist": null },
            "episode_count": 24,
            "reported_ep_count": 26
        }
    })
}

fn page(current: u64, last: u64, total: u64, items: Vec<Value>) -> Value {
    let next = (current < last).then(|| format!("https://api.anica.jp/v1/me/animelist?page={}", current + 1));

    json!({ "data": items, "links": { "next": next }, "meta": { "current_page": current, "last_page": last, "total": total } })
}

async fn list() -> Result<Vec<MediaEntry>, ProviderError> {
    Provider::Anica.fetch_list(&credentials(), MediaType::Anime).await
}

fn message(error: ProviderError) -> String {
    error.to_string()
}

#[laravel::test]
async fn a_three_page_list_is_read_page_by_page_with_the_documented_query(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(
        "api.anica.jp/v1/me/animelist*",
        client::sequence()
            .push(page(1, 3, 5, vec![item(1, 1), item(2, 2)]))
            .push(page(2, 3, 5, vec![item(3, 3), item(4, 4)]))
            .push(page(3, 3, 5, vec![item(5, 5)])),
    );

    let entries = list().await.unwrap();

    let ids: Vec<_> = entries.iter().map(|entry| entry.provider_media_id.as_str()).collect();
    assert_eq!(ids, ["1", "2", "3", "4", "5"]);
    http.assert_sent_count(3);

    for page in 1..=3 {
        http.assert_sent(|request| {
            let url = request.url();
            url.contains(&format!("page={page}"))
                && url.contains("per_page=500")
                && url.contains("include=reminder%2Cnote")
                && request.has_header("authorization", "Bearer secret-token")
                && request.has_header("accept", "application/json")
        });
    }

    Ok(())
}

#[laravel::test]
async fn a_changing_total_between_pages_stores_nothing(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(
        "api.anica.jp/v1/me/animelist*",
        client::sequence()
            .push(page(1, 2, 3, vec![item(1, 1), item(2, 2)]))
            .push(page(2, 2, 4, vec![item(3, 3)])),
    );

    assert_eq!(
        message(list().await.unwrap_err()),
        "Anica returned an incomplete or inconsistent list: the page count or total changed between pages."
    );

    Ok(())
}

#[laravel::test]
async fn a_negative_watched_episode_count_fails_the_whole_list(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(
        "api.anica.jp/v1/me/animelist*",
        page(1, 1, 2, vec![item(1, 1), item(2, -1)]),
    );

    assert_eq!(
        message(list().await.unwrap_err()),
        "Anica returned a list entry with an invalid watched_episodes."
    );

    Ok(())
}

#[laravel::test]
async fn the_same_account_in_another_order_hashes_the_same(_app: Application) -> laravel::Result<()> {
    let format = Provider::Anica.entry_format(MediaType::Anime).unwrap();
    let mut hashes = Vec::new();

    for items in [vec![item(1, 1), item(2, 2)], vec![item(2, 2), item(1, 1)]] {
        let _http = client::fake().with("api.anica.jp/v1/me/animelist*", page(1, 1, 2, items));

        hashes.push(
            CanonicalList::canonicalize(format, list().await.unwrap())
                .await?
                .content_hash,
        );
    }

    assert_eq!(hashes[0], hashes[1]);

    Ok(())
}

#[laravel::test]
async fn changing_only_the_english_title_is_not_a_change(_app: Application) -> laravel::Result<()> {
    let format = Provider::Anica.entry_format(MediaType::Anime).unwrap();
    let mut renamed = item(1, 1);
    renamed["anime"]["title"]["en"] = json!("A new English title");
    let mut hashes = Vec::new();

    for item in [item(1, 1), renamed] {
        let _http = client::fake().with("api.anica.jp/v1/me/animelist*", page(1, 1, 1, vec![item]));

        hashes.push(
            CanonicalList::canonicalize(format, list().await.unwrap())
                .await?
                .content_hash,
        );
    }

    assert_eq!(hashes[0], hashes[1]);

    Ok(())
}

#[laravel::test]
async fn an_entry_is_mapped_to_the_fields_the_entry_format_expects(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with("api.anica.jp/v1/me/animelist*", page(1, 1, 1, vec![item(7, 3)]));

    let entry = list().await.unwrap().remove(0);
    let record = Provider::Anica
        .entry_format(MediaType::Anime)
        .unwrap()
        .normalize(&entry.fields)
        .unwrap();

    assert_eq!(
        (entry.provider_media_id.as_str(), entry.title.as_str()),
        ("7", "Anime 7")
    );
    assert_eq!(record["title_english"], "English 7");
    assert_eq!(record["anilist_id"], "7");
    assert_eq!(record["myanimelist_id"], Value::Null);
    assert_eq!(record["episodes_total"], 24);
    assert_eq!(record["reported_episode_count"], 26);
    assert_eq!(record["score"], Value::Null);
    assert_eq!(record["watched_episode_numbers"], json!([1, 2, 3]));
    assert_eq!(record["note"]["body"], "Rewatching");

    Ok(())
}

#[laravel::test]
async fn titles_fall_back_and_dates_ignore_a_trailing_time(_app: Application) -> laravel::Result<()> {
    let mut entry = item(9, 0);
    entry["anime"]["title"] = json!({ "ro": "  ", "en": null, "jp": " 日本語 " });
    entry["started_watching_on"] = json!("2026-11-01T23:30:00+09:00");
    entry["completed_watching_on"] = json!("2026-11-02 08:00:00");
    let mut untitled = item(10, 0);
    untitled["anime"]["title"] = Value::Null;
    let _http = client::fake().with("api.anica.jp/v1/me/animelist*", page(1, 1, 2, vec![entry, untitled]));

    let entries = list().await.unwrap();

    assert_eq!(entries[0].title, "日本語");
    assert_eq!(entries[0].fields["started_at"], "2026-11-01");
    assert_eq!(entries[0].fields["completed_at"], "2026-11-02");
    assert_eq!(entries[1].title, "10");

    Ok(())
}

#[laravel::test]
async fn badly_shaped_entries_are_rejected_as_a_whole(_app: Application) -> laravel::Result<()> {
    let cases: [(&str, Break); 5] = [
        ("anime.id", |item| item["anime"]["id"] = json!(1.5)),
        ("anime.is_nsfw", |item| item["anime"]["is_nsfw"] = json!("no")),
        ("started_watching_on", |item| {
            item["started_watching_on"] = json!("2026-02-30")
        }),
        ("watched_episode_numbers", |item| {
            item["watched_episode_numbers"] = json!([1, "2"])
        }),
        ("anime", |item| item["anime"] = json!("gone")),
    ];

    for (field, break_it) in cases {
        let mut entry = item(1, 1);
        break_it(&mut entry);
        let _http = client::fake().with("api.anica.jp/v1/me/animelist*", page(1, 1, 1, vec![entry]));

        assert_eq!(
            message(list().await.unwrap_err()),
            format!("Anica returned a list entry with an invalid {field}."),
            "{field}"
        );
    }

    Ok(())
}

#[laravel::test]
async fn an_account_with_no_entries_is_a_valid_empty_list(_app: Application) -> laravel::Result<()> {
    let _http = client::fake().with("api.anica.jp/v1/me/animelist*", page(1, 1, 0, Vec::new()));

    assert!(list().await.unwrap().is_empty());

    Ok(())
}

#[laravel::test]
async fn every_completeness_check_fails_with_its_reason(_app: Application) -> laravel::Result<()> {
    let prefix = "Anica returned an incomplete or inconsistent list: ";
    let unreadable = "Anica returned a list page that could not be read.";

    let cases: Vec<(Vec<Value>, &str)> = vec![
        (vec![page(2, 2, 1, vec![item(1, 1)])], "the pages are not consecutive."),
        (
            vec![page(1, 1, 0, vec![item(1, 1)])],
            "a total of zero requires a single page without entries.",
        ),
        (
            vec![page(1, 2, 0, vec![])],
            "a total of zero requires a single page without entries.",
        ),
        (
            vec![page(1, 1001, 1001, vec![item(1, 1)])],
            "there are more pages than a backup will read.",
        ),
        (
            vec![
                json!({ "data": [item(1, 1)], "links": { "next": "x" }, "meta": { "current_page": 1, "last_page": 1, "total": 1 } }),
            ],
            "the next link disagrees with the last page.",
        ),
        (
            vec![page(1, 1, 2, vec![item(1, 1), item(1, 1)])],
            "an anime appears more than once.",
        ),
        (
            vec![page(1, 1, 1, vec![item(1, 1), item(2, 1)])],
            "there are more entries than the reported total.",
        ),
        (
            vec![page(1, 1, 3, vec![item(1, 1), item(2, 1)])],
            "fewer entries arrived than the reported total.",
        ),
    ];

    for (pages, reason) in cases {
        let mut sequence = client::sequence();
        for body in pages {
            sequence = sequence.push(body);
        }
        let _http = client::fake().with("api.anica.jp/v1/me/animelist*", sequence);

        assert_eq!(
            message(list().await.unwrap_err()),
            format!("{prefix}{reason}"),
            "{reason}"
        );
    }

    for body in [
        json!({ "data": "x", "links": { "next": null }, "meta": { "current_page": 1, "last_page": 1, "total": 0 } }),
        json!({ "data": [], "links": { "next": "" }, "meta": { "current_page": 1, "last_page": 1, "total": 0 } }),
        json!({ "data": [], "links": { "next": null }, "meta": { "current_page": 0, "last_page": 1, "total": 0 } }),
        json!({ "data": [], "meta": {} }),
    ] {
        let _http = client::fake().with("api.anica.jp/v1/me/animelist*", body);

        assert_eq!(message(list().await.unwrap_err()), unreadable);
    }

    Ok(())
}

#[laravel::test]
async fn manga_is_not_supplied(_app: Application) -> laravel::Result<()> {
    let http = client::fake();

    let error = Provider::Anica
        .fetch_list(&credentials(), MediaType::Manga)
        .await
        .unwrap_err();

    assert_eq!(message(error), "The provider does not supply a list of manga.");
    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test]
async fn the_account_is_the_integer_id_and_the_trimmed_username(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(
        "api.anica.jp/v1/me",
        json!({ "data": { "id": 42, "username": "  demo  " } }),
    );

    let account = Provider::Anica.fetch_account(&credentials()).await.unwrap();

    assert_eq!((account.id.as_str(), account.username.as_str()), ("42", "demo"));
    http.assert_sent(|request| {
        request.url() == "https://api.anica.jp/v1/me" && request.has_header("authorization", "Bearer secret-token")
    });

    for body in [
        json!({ "data": { "id": "42", "username": "demo" } }),
        json!({ "data": { "id": 42, "username": "   " } }),
        json!({ "data": { "id": 42 } }),
        json!({ "id": 42, "username": "demo" }),
    ] {
        let _http = client::fake().with("api.anica.jp/v1/me", body);

        assert_eq!(
            message(Provider::Anica.fetch_account(&credentials()).await.unwrap_err()),
            "Anica returned a profile without an account ID and username."
        );
    }

    Ok(())
}

#[laravel::test]
async fn responses_map_to_the_documented_messages(_app: Application) -> laravel::Result<()> {
    let fetch = || async { Provider::Anica.fetch_account(&credentials()).await.unwrap_err() };

    let _http = client::fake().with("api.anica.jp/*", 401);
    let rejected = fetch().await;
    assert_eq!(message(rejected.clone()), "Anica rejected the access token.");
    assert!(rejected.requires_reauthorization());

    let _http = client::fake().with(
        "api.anica.jp/*",
        client::response().status(403).header(
            "www-authenticate",
            r#"Bearer error="insufficient_scope", scope="account:read list:read""#,
        ),
    );
    let forbidden = fetch().await;
    assert_eq!(
        message(forbidden.clone()),
        "Anica refused the request because the access token lacks the required scope (account:read list:read). Authorize the account again."
    );
    assert!(forbidden.requires_reauthorization());

    for header in [r#"Bearer scope="<script>""#, "Bearer", r#"Bearer scope="""#] {
        let _http = client::fake().with(
            "api.anica.jp/*",
            client::response().status(403).header("www-authenticate", header),
        );
        assert!(message(fetch().await).contains("(account:read)"), "{header}");
    }

    let _http = client::fake().with("api.anica.jp/*", 422);
    assert_eq!(
        message(fetch().await),
        "Anica rejected the request as invalid (HTTP 422)."
    );

    let _http = client::fake().with("api.anica.jp/*", 503);
    assert_eq!(message(fetch().await), "Anica responded with HTTP 503.");

    let _http = client::fake().with("api.anica.jp/*", client::failed_connection());
    assert_eq!(message(fetch().await), "Anica could not be reached.");

    let _http = client::fake().with("api.anica.jp/*", "not json at all");
    assert_eq!(
        message(fetch().await),
        "Anica returned a response that could not be read."
    );

    let _http = client::fake().with("api.anica.jp/*", json!([1, 2]));
    assert_eq!(
        message(fetch().await),
        "Anica returned a response that could not be read."
    );

    Ok(())
}

#[laravel::test]
async fn a_429_is_retried_up_to_three_times(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(
        "api.anica.jp/v1/me",
        client::sequence()
            .push(client::response().status(429).header("retry-after", "2"))
            .push(client::response().status(429))
            .push(json!({ "data": { "id": 1, "username": "demo" } })),
    );

    assert_eq!(Provider::Anica.fetch_account(&credentials()).await.unwrap().id, "1");
    http.assert_sent_count(3);

    let http = client::fake().with("api.anica.jp/v1/me", 429);
    let error = Provider::Anica.fetch_account(&credentials()).await.unwrap_err();

    assert_eq!(message(error), "Anica is rate limiting requests. Try again later.");
    http.assert_sent_count(4);

    Ok(())
}

#[laravel::test]
async fn a_retry_after_over_two_minutes_is_not_waited_for(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with(
        "api.anica.jp/v1/me",
        client::response().status(429).header("retry-after", "121"),
    );

    let error = Provider::Anica.fetch_account(&credentials()).await.unwrap_err();

    assert_eq!(
        message(error),
        "Anica is rate limiting requests and asked for a longer wait than a backup holds for. Try again later."
    );
    http.assert_sent_count(1);

    let http = client::fake().with(
        "api.anica.jp/v1/me",
        client::sequence()
            .push(client::response().status(429).header("retry-after", "120"))
            .push(json!({ "data": { "id": 1, "username": "demo" } })),
    );
    assert!(Provider::Anica.fetch_account(&credentials()).await.is_ok());
    http.assert_sent_count(2);

    Ok(())
}

#[laravel::test]
async fn only_a_429_is_retried(_app: Application) -> laravel::Result<()> {
    let http = client::fake().with("api.anica.jp/v1/me", 500);

    assert!(Provider::Anica.fetch_account(&credentials()).await.is_err());
    http.assert_sent_count(1);

    Ok(())
}
