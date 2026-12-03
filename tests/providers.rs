use std::time::Duration;

use app::services::canonical::ListField;
use app::services::providers::{
    Api, AuthFeature, ProviderCredentials, display_name, logo, retry_after, safe_oauth_error_code,
};
use app::support::{AuthenticationType, MediaType, Provider};
use laravel::http::client;
use laravel::testing::prelude::*;
use laravel::time::{Timestamp, ToSpan};
use serde_json::json;

#[test]
fn providers_have_stable_identifiers_and_names() {
    for (provider, identifier, name) in [
        (Provider::Anica, "anica", "Anica"),
        (Provider::MyAnimeList, "mal", "MyAnimeList"),
        (Provider::AniList, "anilist", "AniList"),
    ] {
        assert_eq!(provider.identifier(), identifier);
        assert_eq!(provider.name(), name);
        assert_eq!(Provider::from_identifier(identifier), Some(provider));
    }

    assert_eq!(Provider::from_identifier("pat"), None);
    assert_eq!(Provider::from_identifier("MAL"), None);
}

#[test]
fn an_orphaned_provider_is_labelled_with_its_identifier() {
    assert_eq!(display_name("mal"), "MyAnimeList");
    assert_eq!(display_name("kitsu"), "kitsu");
}

#[test]
fn capabilities_follow_the_provider_table() {
    let anica = Provider::Anica.capabilities();
    assert_eq!(anica.media_types, [MediaType::Anime]);
    assert!(anica.list_fields.contains(&ListField::EpisodesWatched));
    assert!(!anica.list_fields.contains(&ListField::Score));
    assert!(!anica.list_fields.contains(&ListField::ChaptersRead));
    assert_eq!(
        anica.features,
        [AuthFeature::CredentialRenewal, AuthFeature::ExpiryReporting]
    );
    assert!(anica.retrieval_note.unwrap().contains("mature-content setting"));

    let mal = Provider::MyAnimeList.capabilities();
    assert_eq!(mal.media_types, MediaType::ALL);
    assert!(mal.list_fields.contains(&ListField::Score) && mal.list_fields.contains(&ListField::VolumesTotal));
    assert!(mal.renews_credentials());
    assert!(mal.retrieval_note.is_none());

    let anilist = Provider::AniList.capabilities();
    assert_eq!(anilist.features, [AuthFeature::ExpiryReporting]);
    assert!(!anilist.renews_credentials());
}

#[test]
fn authentication_types_match_the_persisted_names() {
    assert_eq!(Provider::Anica.authentication_type(), AuthenticationType::DeviceOauth);
    assert_eq!(
        Provider::MyAnimeList.authentication_type(),
        AuthenticationType::AuthorizationCode
    );
    assert_eq!(
        Provider::AniList.authentication_type(),
        AuthenticationType::AuthorizationCode
    );
}

#[test]
fn renewal_is_declared_for_exactly_the_providers_that_renew() {
    // Anica and MyAnimeList renew; AniList tokens cannot be refreshed.
    let renewing: Vec<_> = Provider::ALL
        .into_iter()
        .filter(|provider| provider.capabilities().renews_credentials())
        .collect();

    assert_eq!(renewing, [Provider::Anica, Provider::MyAnimeList]);
}

#[test]
fn only_supported_media_types_have_an_entry_format() {
    assert!(Provider::Anica.entry_format(MediaType::Anime).is_some());
    assert!(Provider::Anica.entry_format(MediaType::Manga).is_none());
    assert!(!Provider::Anica.supports(MediaType::Manga));

    for provider in [Provider::MyAnimeList, Provider::AniList] {
        for media_type in MediaType::ALL {
            assert!(provider.supports(media_type) && provider.entry_format(media_type).is_some());
        }
    }
}

#[laravel::test]
fn a_logo_is_only_found_for_a_safe_identifier_with_a_file(_app: Application) {
    assert_eq!(logo("anica").as_deref(), Some("/anica.png"));
    assert_eq!(logo("mal").as_deref(), Some("/mal.png"));
    assert_eq!(logo("anilist").as_deref(), Some("/anilist.png"));

    for identifier in ["kitsu", "", "../anica", "anica.png", "ANICA", "a/b"] {
        assert_eq!(logo(identifier), None, "{identifier:?}");
    }
}

#[test]
fn credentials_never_print_their_secrets() {
    let mut credentials = ProviderCredentials::new("access-secret");
    credentials.refresh_token = Some("refresh-secret".into());
    credentials.metadata = json!({ "client_secret": "metadata-secret" });
    credentials.scopes = vec!["account:read".into()];

    let printed = format!("{credentials:?}");

    for secret in ["access-secret", "refresh-secret", "metadata-secret"] {
        assert!(!printed.contains(secret), "{secret}");
    }
    assert!(printed.contains("account:read") && printed.contains("[redacted]"));
}

#[laravel::test]
fn credentials_expire_within_a_window_and_without_an_expiry_never(app: Application) {
    let mut credentials = ProviderCredentials::new("token");
    assert!(!credentials.expires_within(Duration::from_secs(10_000_000)));

    credentials.expires_at = Some(laravel::now().timestamp() + 10.minutes());
    assert!(!credentials.expires_within(Duration::from_secs(300)));
    assert!(credentials.expires_within(Duration::from_secs(600)));

    app.travel(11.minutes());
    assert!(credentials.expires_within(Duration::ZERO));
}

#[test]
fn failures_read_the_same_for_every_provider() {
    let api = Api::new("Example");

    assert_eq!(api.unreachable().to_string(), "Example could not be reached.");
    assert_eq!(
        api.unreadable_response().to_string(),
        "Example returned a response that could not be read."
    );
    assert_eq!(api.status(502).to_string(), "Example responded with HTTP 502.");
    assert_eq!(api.rejected_token().to_string(), "Example rejected the access token.");
    assert!(api.rejected_token().requires_reauthorization());
    assert_eq!(
        api.invalid_entry_field("score").to_string(),
        "Example returned a list entry with an invalid score."
    );
    assert_eq!(
        api.inconsistent_list("a reason").to_string(),
        "Example returned an incomplete or inconsistent list: a reason."
    );
    assert!(!api.status(500).requires_reauthorization());
}

#[test]
fn only_short_lowercase_words_are_shown_as_oauth_error_codes() {
    for good in ["invalid_grant", "access_denied", "a", &"x".repeat(40)] {
        assert_eq!(safe_oauth_error_code(&json!(good)), Some(good), "{good}");
    }

    for bad in [
        json!(""),
        json!("Invalid_Grant"),
        json!("bad code"),
        json!("<script>"),
        json!("x".repeat(41)),
        json!("a1"),
        json!(5),
        json!(null),
    ] {
        assert_eq!(safe_oauth_error_code(&bad), None, "{bad}");
    }
}

async fn wait_asked(header: Option<&str>) -> Option<Duration> {
    let mut response = client::response().status(429);
    if let Some(header) = header {
        response = response.header("retry-after", header);
    }
    let _http = client::fake().with("example.test/*", response);
    let response = client::get("https://example.test/x").await.unwrap();

    retry_after(&response)
}

#[laravel::test]
async fn retry_after_reads_seconds_dates_and_ignores_the_rest(app: Application) -> laravel::Result<()> {
    assert_eq!(wait_asked(Some("90")).await, Some(Duration::from_secs(90)));
    assert_eq!(wait_asked(Some(" 5 ")).await, Some(Duration::from_secs(5)));
    assert_eq!(wait_asked(Some("0")).await, Some(Duration::ZERO));
    assert!(wait_asked(Some("99999999999999999999999")).await.unwrap() > Duration::from_secs(1 << 40));
    assert_eq!(wait_asked(None).await, None);
    assert_eq!(wait_asked(Some("")).await, None);
    assert_eq!(wait_asked(Some("soon")).await, None);

    // An HTTP date counts from the application's clock; one in the past asks for no wait.
    let now: Timestamp = "2026-12-02T10:00:00Z".parse().unwrap();
    app.travel_to(now);
    assert_eq!(
        wait_asked(Some("Wed, 02 Dec 2026 10:01:30 GMT")).await,
        Some(Duration::from_secs(90))
    );
    assert_eq!(
        wait_asked(Some("Wed, 02 Dec 2026 09:00:00 GMT")).await,
        Some(Duration::ZERO)
    );

    Ok(())
}
