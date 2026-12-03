use laravel::inertia::{self, Props, props};
use laravel::prelude::*;
use laravel::time::tz;
use serde_json::json;

use crate::config::anicpy::Anicpy;
use crate::constants::VERSION;
use crate::models::{BackupSettings, ProviderConfiguration, User};

pub struct HandleInertiaRequests;

impl inertia::Middleware for HandleInertiaRequests {
    fn configure(&self, config: inertia::Config) -> inertia::Config {
        config.encrypt_history(true)
    }

    async fn share(&self, request: &Request) -> laravel::Result<Props> {
        let user: Option<User> = request.user().await?;

        Ok(props! {
            name => laravel::config().app.name.clone(),
            appVersion => VERSION.trim(),
            status => request.session().ok().and_then(|session| session.get::<String>("status")),
            providerApps => ProviderConfiguration::saved_apps().await?,
            timezone => BackupSettings::load().await?.timezone,
            timezones => inertia::once(async || timezones()),
            accountsEnabled => laravel::config().section::<Anicpy>().accounts_enabled,
            auth => json!({ "user": user.map(|user| json!({ "name": user.name, "email": user.email })) }),
        })
    }

    fn error_page(&self) -> Option<&str> {
        Some("Error")
    }
}

fn timezones() -> Vec<String> {
    // `localtime` and `posixrules` sit in the zone database's directory but are not zones anyone picks.
    let mut names: Vec<String> = tz::db()
        .available()
        .map(|name| name.as_str().to_owned())
        .filter(|name| !matches!(name.as_str(), "localtime" | "posixrules"))
        .collect();
    names.sort();

    names
}
