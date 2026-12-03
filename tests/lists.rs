use app::models::{
    Connection, ConnectionList, DisplaySettings, ListEntry, ListVersion, NewListEntry, Setting, TitleLanguage,
};
use app::support::{ConnectionStatus, MediaType};
use laravel::model::{create, update};
use laravel::testing::prelude::*;
use serde_json::{Value, json};

async fn account(provider: &str, username: &str) -> laravel::Result<Connection> {
    create!(Connection::factory() { provider: provider, username: username }).await
}

fn anica(title: &str, status: &str, score: Option<&str>, note: Option<&str>) -> (String, Value) {
    (
        title.to_owned(),
        json!({
            "status": status,
            "score": score,
            "episodes_watched": 3,
            "episodes_total": 12,
            "started_at": "2026-11-01",
            "completed_at": null,
            "note": { "body": note, "updated_at": "2026-11-27T08:53:35.578000Z" },
            "title_english": format!("{title} (English)"),
            "type": "tv",
            "is_nsfw": false,
            "watched_episode_numbers": [1, 2, 3],
            "reminder": null,
        }),
    )
}

/// Gives the connection a current version of the list holding these entries.
async fn back_up(
    connection: &Connection,
    media_type: MediaType,
    entries: Vec<(String, Value)>,
) -> laravel::Result<ListVersion> {
    let number = ListVersion::query()
        .filter(ListVersion::connection_id.eq(connection.id))
        .filter(ListVersion::media_type.eq(media_type))
        .count()
        .await? as u32
        + 1;
    let version = create!(ListVersion::factory() {
        connection: connection,
        media_type: media_type,
        version_number: number,
        entry_count: entries.len() as u32,
    })
    .await?;

    let new = entries
        .into_iter()
        .enumerate()
        .map(|(index, (title, data))| NewListEntry {
            provider_media_id: (index + 1).to_string(),
            title,
            entry_hash: format!("hash-{index}"),
            data,
        })
        .collect();
    ListEntry::insert_all(&version, new).await?;

    let existing = ConnectionList::query()
        .filter(ConnectionList::connection_id.eq(connection.id))
        .filter(ConnectionList::media_type.eq(media_type))
        .first()
        .await?;
    let mut list = match existing {
        Some(list) => list,
        None => {
            create!(ConnectionList {
                connection: connection,
                media_type: media_type
            })
            .await?
        }
    };
    update!(list {
        current_version_id: version.id
    })
    .await?;

    Ok(version)
}

fn titles(response: &laravel::testing::TestResponse) -> Vec<String> {
    let page = response.assert_inertia();

    page.prop("entries.data")
        .and_then(Value::as_array)
        .map(|entries| {
            entries
                .iter()
                .map(|entry| entry["title"].as_str().unwrap().to_owned())
                .collect()
        })
        .unwrap_or_default()
}

// 13.1 States

#[laravel::test(app = app::testing::create_without_accounts)]
async fn no_accounts_has_nothing_to_browse(app: Application) {
    app.get("/anime-list")
        .await
        .assert_ok()
        .assert_inertia()
        .component("AnimeList/Index")
        .equals("state", "no_accounts")
        .has_count("candidates", 0)
        .missing("entries");
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn accounts_that_do_not_supply_the_list_say_who_does(app: Application) -> laravel::Result<()> {
    account("anica", "ada").await?;

    app.get("/manga-list")
        .await
        .assert_inertia()
        .component("MangaList/Index")
        .equals("state", "unsupported")
        .equals("supporting", json!(["MyAnimeList", "AniList"]));

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_list_that_was_never_backed_up_is_told_apart_from_one_switched_off(app: Application) -> laravel::Result<()> {
    let mal = account("mal", "zed").await?;

    // Anime is on but has no version yet.
    app.get("/anime-list")
        .await
        .assert_inertia()
        .equals("state", "never_backed_up");
    // MyAnimeList supplies manga, but the list was never switched on.
    app.get("/manga-list")
        .await
        .assert_inertia()
        .equals("state", "disabled");

    create!(ConnectionList {
        connection: &mal,
        media_type: MediaType::Manga,
        enabled: false
    })
    .await?;
    app.get("/manga-list")
        .await
        .assert_inertia()
        .equals("state", "disabled");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_version_without_entries_is_empty(app: Application) -> laravel::Result<()> {
    let connection = account("anica", "ada").await?;
    back_up(&connection, MediaType::Anime, vec![]).await?;

    app.get("/anime-list")
        .await
        .assert_inertia()
        .equals("state", "empty")
        .equals("version.entries", 0)
        .missing("entries");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_page_shows_the_version_line_and_columns_the_provider_supplies(app: Application) -> laravel::Result<()> {
    let connection = account("anica", "ada").await?;
    let version = back_up(
        &connection,
        MediaType::Anime,
        vec![anica("A", "watching", Some("8.00"), None)],
    )
    .await?;

    app.get("/anime-list")
        .await
        .assert_inertia()
        .equals("state", "ready")
        .equals("connection.id", connection.uuid.to_string())
        .equals("connection.username", "ada")
        .equals("connection.provider", "anica")
        .equals("version.number", version.version_number)
        .equals("version.entries", 1)
        .equals(
            "columns",
            json!({ "status": true, "progress": true, "chapters": false, "volumes": false, "score": true }),
        )
        .equals("notices", json!([]));

    Ok(())
}

// Accounts

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_account_select_lists_candidates_and_switching_shows_that_accounts_list(
    app: Application,
) -> laravel::Result<()> {
    let ada = account("anica", "ada").await?;
    let zed = account("mal", "zed").await?;
    back_up(&ada, MediaType::Anime, vec![anica("Ada show", "watching", None, None)]).await?;
    back_up(
        &zed,
        MediaType::Anime,
        vec![
            anica("Zed one", "watching", None, None),
            anica("Zed two", "watching", None, None),
        ],
    )
    .await?;

    app.get("/anime-list")
        .await
        .assert_inertia()
        .has_count("candidates", 2)
        .equals("candidates.0.label", "ada (Anica)")
        .equals("candidates.1.label", "zed (MyAnimeList)")
        .equals("candidates.1.name", "zed")
        .equals("candidates.1.provider", "myanimelist")
        .equals("connection.username", "ada")
        .equals("version.entries", 1);

    app.get(format!("/anime-list?connection={}", zed.uuid))
        .await
        .assert_inertia()
        .equals("connection.username", "zed")
        .equals("version.entries", 2);

    // An unknown account falls back to the first.
    app.get("/anime-list?connection=0197a2c4-0000-7000-8000-000000000000")
        .await
        .assert_inertia()
        .equals("connection.username", "ada");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_disconnected_or_flagged_account_is_browsable_with_a_notice(app: Application) -> laravel::Result<()> {
    let mut connection = account("anica", "ada").await?;
    back_up(&connection, MediaType::Anime, vec![anica("A", "watching", None, None)]).await?;

    update!(connection {
        status: ConnectionStatus::Disconnected
    })
    .await?;
    app.get("/anime-list")
        .await
        .assert_inertia()
        .equals("state", "ready")
        .equals(
            "notices",
            json!(["This account is disconnected. You are browsing its last backup."]),
        );

    update!(connection {
        status: ConnectionStatus::ReauthorizationRequired
    })
    .await?;
    app.get("/anime-list").await.assert_inertia().equals(
        "notices",
        json!(["This account must be authorized again. You are browsing its last backup."]),
    );

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_list_switched_off_keeps_its_last_backup_with_a_notice(app: Application) -> laravel::Result<()> {
    let connection = account("mal", "zed").await?;
    back_up(
        &connection,
        MediaType::Manga,
        vec![("Berserk".to_owned(), json!({ "status": "reading" }))],
    )
    .await?;
    update!(ConnectionList::query().filter(ConnectionList::connection_id.eq(connection.id)).filter(ConnectionList::media_type.eq(MediaType::Manga)) { enabled: false }).await?;

    app.get("/manga-list")
        .await
        .assert_inertia()
        .equals("state", "ready")
        .equals(
            "notices",
            json!(["The manga list is no longer backed up for this account. You are browsing its last backup."]),
        );

    Ok(())
}

// Titles

async fn show_titles_in(language: TitleLanguage) -> laravel::Result<()> {
    let mut settings = DisplaySettings::load().await?;
    settings.title_language = language;
    settings.store().await
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_chosen_title_leads_and_the_others_follow_in_order_when_one_is_missing(
    app: Application,
) -> laravel::Result<()> {
    let connection = account("anilist", "mika").await?;
    let titled = |romaji: Option<&str>, english: Option<&str>, native: Option<&str>| {
        (
            "Fallback".to_owned(),
            json!({ "status": "CURRENT", "titles": { "romaji": romaji, "english": english, "native": native } }),
        )
    };
    back_up(
        &connection,
        MediaType::Anime,
        vec![
            titled(Some("Shingeki no Kyojin"), Some("Attack on Titan"), Some("進撃の巨人")),
            titled(Some("Romaji only"), None, None),
            titled(None, Some("English only"), None),
            titled(None, None, Some("ネイティブ")),
            titled(Some(" "), Some("English after blank romaji"), None),
            titled(None, None, None),
        ],
    )
    .await?;

    let listed = |language: TitleLanguage| {
        let app = &app;

        async move {
            show_titles_in(language).await?;

            let mut shown = titles(&app.get("/anime-list?sortBy=title&sortDirection=asc").await);
            shown.sort();

            Ok::<_, laravel::Error>(shown)
        }
    };

    assert_eq!(
        listed(TitleLanguage::Romaji).await?,
        [
            "English after blank romaji",
            "English only",
            "Fallback",
            "Romaji only",
            "Shingeki no Kyojin",
            "ネイティブ"
        ]
    );
    assert_eq!(
        listed(TitleLanguage::English).await?,
        [
            "Attack on Titan",
            "English after blank romaji",
            "English only",
            "Fallback",
            "Romaji only",
            "ネイティブ"
        ]
    );
    assert_eq!(
        listed(TitleLanguage::Japanese).await?,
        [
            "English after blank romaji",
            "English only",
            "Fallback",
            "Romaji only",
            "ネイティブ",
            "進撃の巨人"
        ]
    );

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn anica_and_myanimelist_keep_the_own_title_as_the_romaji_one(app: Application) -> laravel::Result<()> {
    let anica_account = account("anica", "ada").await?;
    back_up(
        &anica_account,
        MediaType::Anime,
        vec![(
            "Romaji title".to_owned(),
            json!({ "status": "watching", "title_english": "English title", "title_japanese": null }),
        )],
    )
    .await?;

    show_titles_in(TitleLanguage::English).await?;
    assert_eq!(titles(&app.get("/anime-list").await), ["English title"]);
    // Japanese is missing, so romaji comes next, which Anica keeps as its own title.
    show_titles_in(TitleLanguage::Japanese).await?;
    assert_eq!(titles(&app.get("/anime-list").await), ["Romaji title"]);

    let mal = account("mal", "zed").await?;
    back_up(
        &mal,
        MediaType::Manga,
        vec![(
            "Main title".to_owned(),
            json!({ "alternative_titles": { "en": "English title", "ja": "日本語", "synonyms": [] }, "status": "reading" }),
        )],
    )
    .await?;
    let uri = format!("/manga-list?connection={}", mal.uuid);

    show_titles_in(TitleLanguage::Romaji).await?;
    assert_eq!(titles(&app.get(&uri).await), ["Main title"]);
    show_titles_in(TitleLanguage::English).await?;
    assert_eq!(titles(&app.get(&uri).await), ["English title"]);
    show_titles_in(TitleLanguage::Japanese).await?;
    assert_eq!(titles(&app.get(&uri).await), ["日本語"]);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn search_and_ordering_follow_the_titles_while_search_matches_every_one(app: Application) -> laravel::Result<()> {
    let connection = account("anilist", "mika").await?;
    let titled = |romaji: &str, english: &str| {
        (
            romaji.to_owned(),
            json!({ "status": "CURRENT", "titles": { "romaji": romaji, "english": english, "native": null } }),
        )
    };
    back_up(
        &connection,
        MediaType::Anime,
        vec![
            titled("Alpha", "Zulu"),
            titled("Bravo", "Yankee"),
            titled("Charlie", "Xray"),
        ],
    )
    .await?;

    show_titles_in(TitleLanguage::English).await?;
    assert_eq!(titles(&app.get("/anime-list").await), ["Xray", "Yankee", "Zulu"]);
    assert_eq!(
        titles(&app.get("/anime-list?sortBy=title&sortDirection=desc").await),
        ["Zulu", "Yankee", "Xray"]
    );
    // The romaji title still finds the entry, which is shown by its English one.
    assert_eq!(titles(&app.get("/anime-list?q=brav").await), ["Yankee"]);
    assert_eq!(titles(&app.get("/anime-list?q=yank").await), ["Yankee"]);

    Ok(())
}

// Search, status and sorting

async fn sample(_app: &Application) -> laravel::Result<Connection> {
    let connection = account("anica", "ada").await?;
    back_up(
        &connection,
        MediaType::Anime,
        vec![
            anica("Death Note", "completed", Some("9.00"), None),
            anica(
                "Cowboy Bebop",
                "completed",
                Some("10.00"),
                Some("Not about death at all, but it ends"),
            ),
            anica("Naruto", "watching", Some("7.50"), Some("100% filler?")),
            anica("one piece", "watching", None, None),
            anica("Bleach", "dropped", None, None),
            anica("Under_score", "planning", Some("6.00"), None),
        ],
    )
    .await?;

    Ok(connection)
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn search_matches_titles_and_notes_case_insensitively_and_nothing_else(app: Application) -> laravel::Result<()> {
    sample(&app).await?;

    let page = app.get("/anime-list?q=DEATH").await;
    assert_eq!(titles(&page), ["Cowboy Bebop", "Death Note"]);
    page.assert_inertia().equals("filters.q", "DEATH");

    // Wildcards in the search are text, not patterns.
    assert_eq!(titles(&app.get("/anime-list?q=100%25").await), ["Naruto"]);
    assert_eq!(titles(&app.get("/anime-list?q=_").await), ["Under_score"]);
    assert_eq!(titles(&app.get("/anime-list?q=%25").await), ["Naruto"]);
    assert!(titles(&app.get("/anime-list?q=zzz").await).is_empty());

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_status_filter_is_exact_and_the_counts_cover_the_whole_version(app: Application) -> laravel::Result<()> {
    sample(&app).await?;

    let page = app.get("/anime-list?status=completed").await;
    assert_eq!(titles(&page), ["Cowboy Bebop", "Death Note"]);
    page.assert_inertia().equals(
        "statuses",
        json!([
            { "value": "completed", "count": 2 },
            { "value": "dropped", "count": 1 },
            { "value": "planning", "count": 1 },
            { "value": "watching", "count": 2 },
        ]),
    );

    // Combined with a search.
    assert_eq!(
        titles(&app.get("/anime-list?status=completed&q=note").await),
        ["Death Note"]
    );

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn titles_sort_case_insensitively_in_either_direction(app: Application) -> laravel::Result<()> {
    sample(&app).await?;

    assert_eq!(
        titles(&app.get("/anime-list").await),
        [
            "Bleach",
            "Cowboy Bebop",
            "Death Note",
            "Naruto",
            "one piece",
            "Under_score"
        ]
    );
    assert_eq!(
        titles(&app.get("/anime-list?sortBy=title&sortDirection=desc").await),
        [
            "Under_score",
            "one piece",
            "Naruto",
            "Death Note",
            "Cowboy Bebop",
            "Bleach"
        ]
    );

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn scores_sort_numerically_with_missing_ones_first_ascending_and_last_descending(
    app: Application,
) -> laravel::Result<()> {
    sample(&app).await?;

    // 10 is above 9, not below it as text would put it; entries without a score tie by title.
    assert_eq!(
        titles(&app.get("/anime-list?sortBy=score&sortDirection=desc").await),
        [
            "Cowboy Bebop",
            "Death Note",
            "Naruto",
            "Under_score",
            "Bleach",
            "one piece"
        ]
    );
    assert_eq!(
        titles(&app.get("/anime-list?sortBy=score&sortDirection=asc").await),
        [
            "Bleach",
            "one piece",
            "Under_score",
            "Naruto",
            "Death Note",
            "Cowboy Bebop"
        ]
    );

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn status_sorts_with_ties_broken_by_title_and_unknown_columns_are_ignored(
    app: Application,
) -> laravel::Result<()> {
    sample(&app).await?;

    assert_eq!(
        titles(&app.get("/anime-list?sortBy=status").await),
        [
            "Cowboy Bebop",
            "Death Note",
            "Bleach",
            "Under_score",
            "Naruto",
            "one piece"
        ]
    );
    // Anica has no chapters, and nonsense is nonsense: both fall back to the title.
    for sort in ["chapters", "nonsense", "data", ""] {
        assert_eq!(
            titles(&app.get(format!("/anime-list?sortBy={sort}")).await)[0],
            "Bleach",
            "sorting by {sort:?}"
        );
    }

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn rows_carry_what_the_columns_show(app: Application) -> laravel::Result<()> {
    sample(&app).await?;

    app.get("/anime-list?q=naruto")
        .await
        .assert_inertia()
        .first("entries.data", |row| {
            row.has("id")
                .equals("title", "Naruto")
                .equals("status", "watching")
                .equals("score", "7.50")
                .equals("progress", json!({ "done": 3, "total": 12 }))
                .equals("chapters", json!(null))
                .equals("volumes", json!(null))
                .equals("url", "https://anica.jp/anime/3")
        });

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_row_links_to_the_providers_page_for_the_entry(app: Application) -> laravel::Result<()> {
    let url_of = |response: laravel::testing::TestResponse| {
        response.assert_inertia().prop("entries.data").unwrap()[0]["url"].clone()
    };

    let mal = account("mal", "zed").await?;
    back_up(
        &mal,
        MediaType::Anime,
        vec![("A".to_owned(), json!({ "status": "watching" }))],
    )
    .await?;
    back_up(
        &mal,
        MediaType::Manga,
        vec![("B".to_owned(), json!({ "status": "reading" }))],
    )
    .await?;
    let anilist = account("anilist", "mika").await?;
    back_up(
        &anilist,
        MediaType::Anime,
        vec![("C".to_owned(), json!({ "status": "CURRENT" }))],
    )
    .await?;
    let anica_account = account("anica", "ada").await?;
    back_up(
        &anica_account,
        MediaType::Anime,
        vec![anica("D", "watching", None, None)],
    )
    .await?;

    assert_eq!(
        url_of(app.get(format!("/anime-list?connection={}", mal.uuid)).await),
        "https://myanimelist.net/anime/1"
    );
    assert_eq!(
        url_of(app.get(format!("/manga-list?connection={}", mal.uuid)).await),
        "https://myanimelist.net/manga/1"
    );
    assert_eq!(
        url_of(app.get(format!("/anime-list?connection={}", anilist.uuid)).await),
        "https://anilist.co/anime/1"
    );
    assert_eq!(
        url_of(app.get(format!("/anime-list?connection={}", anica_account.uuid)).await),
        "https://anica.jp/anime/1"
    );

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn manga_rows_have_chapters_and_volumes(app: Application) -> laravel::Result<()> {
    let connection = account("mal", "zed").await?;
    back_up(
        &connection,
        MediaType::Manga,
        vec![(
            "Berserk".to_owned(),
            json!({ "status": "reading", "score": 10, "num_chapters_read": 100, "num_chapters": null, "num_volumes_read": 12, "num_volumes": 41, "comments": "dark" }),
        )],
    )
    .await?;

    app.get("/manga-list")
        .await
        .assert_inertia()
        .equals(
            "columns",
            json!({ "status": true, "progress": false, "chapters": true, "volumes": true, "score": true }),
        )
        .first("entries.data", |row| {
            row.has("id")
                .equals("title", "Berserk")
                .equals("status", "reading")
                .equals("score", "10")
                .equals("chapters", json!({ "done": 100, "total": null }))
                .equals("volumes", json!({ "done": 12, "total": 41 }))
                .equals("progress", json!(null))
                .equals("url", "https://myanimelist.net/manga/1")
        });

    Ok(())
}

// Paging

async fn many(connection: &Connection, count: usize) -> laravel::Result<()> {
    let entries = (0..count)
        .map(|index| anica(&format!("Show {index:04}"), "watching", None, None))
        .collect();
    back_up(connection, MediaType::Anime, entries).await?;

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_paginated_view_shows_twenty_five_to_a_page(app: Application) -> laravel::Result<()> {
    let connection = account("anica", "ada").await?;
    many(&connection, 60).await?;

    app.get("/anime-list")
        .await
        .assert_inertia()
        .equals("fullView", false)
        .has_count("entries.data", 25)
        .equals("entries.total", 60)
        .equals("entries.last_page", 3);
    let page = app.get("/anime-list?page=3&q=show").await.assert_inertia();
    page.has_count("entries.data", 10).equals("entries.current_page", 3);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_paginated_view_follows_the_chosen_page_size(app: Application) -> laravel::Result<()> {
    Setting::put("list_page_size", Some(json!(50))).await?;
    let connection = account("anica", "ada").await?;
    many(&connection, 120).await?;

    app.get("/anime-list")
        .await
        .assert_inertia()
        .has_count("entries.data", 50)
        .equals("entries.last_page", 3);

    // A size nobody offers reads as the default.
    Setting::put("list_page_size", Some(json!(7))).await?;
    app.get("/anime-list")
        .await
        .assert_inertia()
        .has_count("entries.data", 25);

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_full_view_sends_every_matching_entry_in_one_response(app: Application) -> laravel::Result<()> {
    Setting::put("list_view", Some(json!("full"))).await?;
    let connection = account("anica", "ada").await?;
    many(&connection, 60).await?;

    app.get("/anime-list")
        .await
        .assert_inertia()
        .equals("fullView", true)
        .has_count("entries.data", 60)
        .equals("entries.total", 60)
        .equals("entries.last_page", 1);

    // Searching narrows the one page instead of adding to it.
    app.get("/anime-list?q=Show%200001")
        .await
        .assert_inertia()
        .has_count("entries.data", 1);

    Ok(())
}

// 13.3 Entry details

#[laravel::test(app = app::testing::create_without_accounts)]
async fn details_load_on_demand_and_show_only_what_is_supplied(app: Application) -> laravel::Result<()> {
    let connection = account("anica", "ada").await?;
    let version = back_up(
        &connection,
        MediaType::Anime,
        vec![anica("Death Note", "completed", Some("9.00"), Some("Great"))],
    )
    .await?;
    let entry = ListEntry::query()
        .filter(ListEntry::list_version_id.eq(version.id))
        .first()
        .await?
        .unwrap();

    // Not part of an ordinary visit.
    app.get("/anime-list").await.assert_inertia().missing("entry");

    let page = app
        .get(format!("/anime-list?entry={}", entry.id))
        .await
        .assert_inertia();
    page.reload_only(&["entry"]).await.scope("entry", |details| {
        details
            .equals("id", entry.id)
            .equals("title", "Death Note")
            .equals("status", "completed")
            .equals("score", "9.00")
            .equals("started", "Nov 1, 2026")
            .equals("completed", json!(null))
            .equals("notes", "Great")
            .equals(
                "progress",
                json!([{ "label": "Progress", "value": "3 of 12 episodes" }]),
            )
            .equals(
                "personal",
                json!([{ "label": "Watched episode numbers", "value": "[1, 2, 3]" }]),
            )
            .satisfies("more", |facts: Vec<Value>| {
                facts.first() == Some(&json!({ "label": "Romaji title", "value": "Death Note" }))
                    && facts.contains(&json!({ "label": "English title", "value": "Death Note (English)" }))
                    && facts.contains(&json!({ "label": "Adult content", "value": "No" }))
                    && facts.contains(&json!({ "label": "Type", "value": "tv" }))
            })
    });

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn the_details_name_the_romaji_title_unless_it_only_repeats_another_one(app: Application) -> laravel::Result<()> {
    let connection = account("mal", "zed").await?;
    let mal = |title: &str, english: &str| {
        (
            title.to_owned(),
            json!({ "status": "watching", "alternative_titles": { "en": english, "ja": "日本語", "synonyms": [] } }),
        )
    };
    let version = back_up(
        &connection,
        MediaType::Anime,
        vec![
            mal("Shingeki no Kyojin", "Attack on Titan"),
            mal("Death Note", "Death Note"),
        ],
    )
    .await?;

    for (title, shown) in [("Shingeki no Kyojin", true), ("Death Note", false)] {
        let entry = ListEntry::query()
            .filter(ListEntry::list_version_id.eq(version.id))
            .filter(ListEntry::title.eq(title))
            .first()
            .await?
            .unwrap();

        app.get(format!("/anime-list?entry={}", entry.id))
            .await
            .assert_inertia()
            .reload_only(&["entry"])
            .await
            .scope("entry", |details| {
                details
                    .satisfies("more", |facts: Vec<Value>| {
                        facts.contains(&json!({ "label": "Romaji title", "value": title })) == shown
                    })
                    .etc()
            });
    }

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn an_entry_of_another_version_or_list_is_refused(app: Application) -> laravel::Result<()> {
    let ada = account("anica", "ada").await?;
    let zed = account("mal", "zed").await?;
    let old = back_up(&ada, MediaType::Anime, vec![anica("Old", "watching", None, None)]).await?;
    let old_entry = ListEntry::query()
        .filter(ListEntry::list_version_id.eq(old.id))
        .first()
        .await?
        .unwrap();
    // A newer version replaces it as the current one.
    back_up(&ada, MediaType::Anime, vec![anica("New", "watching", None, None)]).await?;
    let other = back_up(&zed, MediaType::Anime, vec![anica("Zed's", "watching", None, None)]).await?;
    let other_entry = ListEntry::query()
        .filter(ListEntry::list_version_id.eq(other.id))
        .first()
        .await?
        .unwrap();

    for id in [old_entry.id, other_entry.id, 999_999] {
        let page = app.get(format!("/anime-list?entry={id}")).await.assert_inertia();
        page.reload_only(&["entry"]).await.equals("entry", json!(null));
    }

    // The manga list of the same account does not reach into the anime list either.
    app.get(format!("/manga-list?entry={}", other_entry.id))
        .await
        .assert_inertia()
        .missing("entry");

    Ok(())
}

#[laravel::test(app = app::testing::create_without_accounts)]
async fn a_provider_that_is_no_longer_registered_shows_every_stored_field(app: Application) -> laravel::Result<()> {
    let connection = account("ghost", "casper").await?;
    let version = back_up(
        &connection,
        MediaType::Anime,
        vec![(
            "Boo".to_owned(),
            json!({ "watch_state": "done", "times_seen": 2, "secret_flag": true, "empty": [], "gone": null }),
        )],
    )
    .await?;
    let entry = ListEntry::query()
        .filter(ListEntry::list_version_id.eq(version.id))
        .first()
        .await?
        .unwrap();

    let page = app
        .get(format!("/anime-list?entry={}", entry.id))
        .await
        .assert_inertia();
    page.equals("state", "ready").equals(
        "columns",
        json!({ "status": false, "progress": false, "chapters": false, "volumes": false, "score": false }),
    );
    page.reload_only(&["entry"]).await.scope("entry", |details| {
        details
            .equals(
                "more",
                json!([
                    { "label": "Watch state", "value": "done" },
                    { "label": "Times seen", "value": "2" },
                    { "label": "Secret flag", "value": "Yes" },
                ]),
            )
            .etc()
    });

    Ok(())
}
