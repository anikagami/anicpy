use laravel::http::Download;
use laravel::prelude::*;

use crate::actions::logs;

/// `GET /settings/logs/{file}/download`. Only a name in the current listing is served, so nothing else on the
/// disk can be reached through the parameter.
pub async fn show(Params(file): Params<String>) -> laravel::Result<Download> {
    let Some(opened) = logs::open(&file).await? else {
        return Err(laravel::abort(404));
    };

    Ok(Download::try_stream(file, opened.stream)
        .content_type("text/plain; charset=UTF-8")
        .with_header("x-content-type-options", "nosniff"))
}
