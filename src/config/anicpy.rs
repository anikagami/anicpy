use laravel::config::{Env, Section};

const ANICA_ISSUER_URL: &str = "https://anica.jp";
const ANICA_API_URL: &str = "https://api.anica.jp/v1";

#[derive(Clone, Debug, Section)]
pub struct Anicpy {
    #[env(with = accounts_enabled, default = true)]
    pub accounts_enabled: bool,
    /// Proxies whose `X-Forwarded-*` headers are believed: empty for none, `*` for every sender, or addresses
    /// and networks.
    #[env(with = trusted_proxies)]
    pub trusted_proxies: Vec<String>,
    #[env("ANICA_ISSUER_URL")]
    anica_issuer_url: Option<String>,
    #[env("ANICA_API_URL")]
    anica_api_url: Option<String>,
}

impl Anicpy {
    pub fn anica_issuer_url(&self) -> Result<String, String> {
        base_url("ANICA_ISSUER_URL", self.anica_issuer_url.as_deref(), ANICA_ISSUER_URL)
    }

    pub fn anica_api_url(&self) -> Result<String, String> {
        base_url("ANICA_API_URL", self.anica_api_url.as_deref(), ANICA_API_URL)
    }
}

// Only an explicit "off" word turns accounts off, so a typo never opens the application up...
fn accounts_enabled(env: &Env) -> Option<bool> {
    let value = env.get::<String>("ACCOUNT")?;

    Some(!matches!(
        value.trim().to_lowercase().as_str(),
        "false" | "0" | "no" | "off"
    ))
}

fn trusted_proxies(env: &Env) -> Option<Vec<String>> {
    let value = env.get::<String>("TRUSTED_PROXIES")?;

    if value.trim().eq_ignore_ascii_case("none") {
        return Some(Vec::new());
    }

    let proxies = value.split(',').map(str::trim).filter(|proxy| !proxy.is_empty());

    Some(proxies.map(str::to_owned).collect())
}

fn base_url(variable: &str, configured: Option<&str>, default: &str) -> Result<String, String> {
    let url = configured
        .map(|url| url.trim().trim_end_matches('/'))
        .filter(|url| !url.is_empty())
        .unwrap_or(default);

    if has_http_host(url) {
        Ok(url.to_owned())
    } else {
        Err(format!("Anica is misconfigured: {variable} must be an http(s) URL."))
    }
}

fn has_http_host(url: &str) -> bool {
    let lowercase = url.to_ascii_lowercase();
    let Some(rest) = lowercase
        .strip_prefix("https://")
        .or_else(|| lowercase.strip_prefix("http://"))
    else {
        return false;
    };

    let host = rest.split(['/', '?', '#']).next().unwrap_or_default();

    !host.is_empty() && !url.contains(char::is_whitespace)
}
