use laravel::foundation::ApplicationBuilder;
use laravel::http::client::Client;
use laravel::time::ToSpan;
use laravel::validation::PasswordRule;
use laravel::{Application, inertia, model};

use crate::config::anicpy::Anicpy;
use crate::http::middleware::HandleInertiaRequests;
use crate::models::User;
use crate::routes;

pub fn configure() -> ApplicationBuilder {
    Application::configure()
        .with_migrations(laravel::db::migrations!("database/migrations"))
        .with_schema(laravel::db::schema!("database/schema"))
        .with_auth(|auth, _| {
            auth.session::<model::Users<User>>();
        })
        .with_services(|app| {
            app.instance(PasswordRule::min(8).letters().mixed_case().numbers());
            // Providers answer within seconds or not at all; the 30 s request timeout stays the default.
            app.instance(Client::new().connect_timeout(5.seconds()));
        })
        .with_routing(|routing, config| {
            let accounts_enabled = config.section::<Anicpy>().accounts_enabled;

            routing
                .web(move |route| routes::web::routes(route, accounts_enabled))
                .health("/up");
        })
        .with_middleware(|middleware, config| {
            let proxies = &config.section::<Anicpy>().trusted_proxies;

            if !proxies.is_empty() {
                middleware
                    .try_trust_proxies(proxies)
                    .expect("`TRUSTED_PROXIES` must be `none`, `*`, or a list of IP addresses and networks");
            }

            middleware.web(|web| {
                web.append(inertia::middleware(HandleInertiaRequests));
            });
        })
}

pub fn create() -> Application {
    configure().create()
}
