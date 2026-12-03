use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::validation::invalid;

use crate::constants::LIST_PAGE_SIZES;
use crate::models::{DisplaySettings, ListView, TitleLanguage};
use crate::support::{ToastKind, flash_toast};

#[laravel::input]
#[validate(anyone)]
pub struct Update {
    list_view: Option<ListView>,
    title_language: Option<TitleLanguage>,
    page_size: Option<u32>,
}

pub async fn edit() -> laravel::Result<Page> {
    Ok(inertia::render("Settings/Appearance", {
        let settings = DisplaySettings::load().await?;

        props! {
            listView => settings.list_view,
            titleLanguage => settings.title_language,
            pageSize => settings.page_size,
            pageSizes => LIST_PAGE_SIZES,
        }
    }))
}

/// Saved the moment the choice changes.
pub async fn update(Valid(form): Valid<Update>) -> laravel::Result<Redirect> {
    let current = DisplaySettings::load().await?;
    let page_size = match form.page_size {
        Some(size) if LIST_PAGE_SIZES.contains(&size) => size,
        Some(_) => invalid!(page_size => "Choose 25, 50 or 100 entries."),
        None => current.page_size,
    };

    DisplaySettings {
        list_view: form.list_view.unwrap_or(current.list_view),
        title_language: form.title_language.unwrap_or(current.title_language),
        page_size,
    }
    .store()
    .await?;

    flash_toast(ToastKind::Success, "List display saved.")?;

    Ok(Redirect::back())
}
