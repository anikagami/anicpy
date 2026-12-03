use app::config::anicpy::Anicpy;
use laravel::config::Env;

fn anicpy(variables: &[(&str, &str)]) -> Anicpy {
    let mut env = Env::default();
    env.set(
        variables
            .iter()
            .map(|(key, value)| ((*key).to_owned(), (*value).to_owned()))
            .collect(),
    );

    Anicpy::from_env(&env)
}

#[test]
fn only_an_explicit_off_word_disables_accounts() {
    for (value, enabled) in [
        ("false", false),
        ("FALSE", false),
        ("0", false),
        ("no", false),
        ("No", false),
        ("off", false),
        ("  OFF  ", false),
        ("true", true),
        ("1", true),
        ("yes", true),
        ("on", true),
        ("flase", true),
        ("disabled", true),
        ("", true),
        ("   ", true),
    ] {
        assert_eq!(
            anicpy(&[("ACCOUNT", value)]).accounts_enabled,
            enabled,
            "ACCOUNT={value:?}"
        );
    }
}

#[test]
fn accounts_are_enabled_when_the_variable_is_missing() {
    assert!(anicpy(&[]).accounts_enabled);
}

#[test]
fn forwarded_headers_are_untrusted_unless_proxies_are_listed() {
    for value in ["", "none", "NONE", " none ", " , "] {
        assert!(
            anicpy(&[("TRUSTED_PROXIES", value)]).trusted_proxies.is_empty(),
            "TRUSTED_PROXIES={value:?}"
        );
    }
    assert!(anicpy(&[]).trusted_proxies.is_empty());

    assert_eq!(anicpy(&[("TRUSTED_PROXIES", "*")]).trusted_proxies, ["*"]);
    assert_eq!(
        anicpy(&[("TRUSTED_PROXIES", "10.0.0.0/8, 192.168.1.1 ,")]).trusted_proxies,
        ["10.0.0.0/8", "192.168.1.1"]
    );
}

#[test]
fn anica_urls_default_when_blank_and_lose_trailing_slashes() {
    let defaults = anicpy(&[]);
    assert_eq!(defaults.anica_issuer_url().unwrap(), "https://anica.jp");
    assert_eq!(defaults.anica_api_url().unwrap(), "https://api.anica.jp/v1");

    let blank = anicpy(&[("ANICA_ISSUER_URL", "  "), ("ANICA_API_URL", "")]);
    assert_eq!(blank.anica_issuer_url().unwrap(), "https://anica.jp");
    assert_eq!(blank.anica_api_url().unwrap(), "https://api.anica.jp/v1");

    let custom = anicpy(&[
        ("ANICA_ISSUER_URL", " http://localhost:9000// "),
        ("ANICA_API_URL", "https://api.example.test/v2/"),
    ]);
    assert_eq!(custom.anica_issuer_url().unwrap(), "http://localhost:9000");
    assert_eq!(custom.anica_api_url().unwrap(), "https://api.example.test/v2");
}

#[test]
fn anica_urls_must_be_http_or_https() {
    for value in [
        "ftp://anica.jp",
        "anica.jp",
        "https://",
        "http:///path",
        "https://anica .jp",
        "javascript:alert(1)",
    ] {
        let configured = anicpy(&[("ANICA_ISSUER_URL", value), ("ANICA_API_URL", value)]);

        assert_eq!(
            configured.anica_issuer_url().unwrap_err(),
            "Anica is misconfigured: ANICA_ISSUER_URL must be an http(s) URL.",
            "{value:?}"
        );
        assert_eq!(
            configured.anica_api_url().unwrap_err(),
            "Anica is misconfigured: ANICA_API_URL must be an http(s) URL.",
            "{value:?}"
        );
    }
}
