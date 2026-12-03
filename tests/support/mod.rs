#![allow(dead_code)]

use app::models::{Connection, Credential};
use laravel::model::create;
use laravel::time::{Dates, ToSpan};
use serde_json::{Value, json};

/// One Anica list item, as `GET /me/animelist` returns it.
pub fn anica_item(id: u64, watched: i64) -> Value {
    json!({
        "status": "watching",
        "watched_episodes": watched,
        "started_watching_on": "2026-11-01",
        "completed_watching_on": null,
        "watched_episode_numbers": [3, 1, 2],
        "note": { "body": "Rewatching", "updated_at": "2026-11-27T08:53:35.578000Z" },
        "reminder": null,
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

/// A single-page answer of `GET /me/animelist`.
pub fn anica_list(items: Vec<Value>) -> Value {
    let total = items.len();

    json!({ "data": items, "links": { "next": null }, "meta": { "current_page": 1, "last_page": 1, "total": total } })
}

pub async fn anica_connection() -> laravel::Result<Connection> {
    let connection =
        create!(Connection::factory() { provider: "anica", provider_user_id: "42", username: "ada" }).await?;

    create!(Credential::factory() {
        connection: &connection,
        token: "access",
        refresh_token: "refresh",
        expires_at: laravel::now().timestamp().plus(60.days()),
    })
    .await?;

    Ok(connection)
}
