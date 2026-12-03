use laravel::db::{self, Condition, sqlx::AssertSqlSafe};

use crate::models::{ListEntry, TitleLanguage};
use crate::services::canonical::EntryFormat;

use super::browse::lookup;

/// The titles of a record in the order the administrator prefers them. A `None` is the entry's own `title`,
/// which is also the last resort when every other title is blank.
#[derive(Clone, Debug)]
pub struct Titles(Vec<Option<&'static str>>);

impl Titles {
    pub fn new(format: Option<EntryFormat>, language: TitleLanguage) -> Self {
        let Some(format) = format else {
            return Self(vec![None]);
        };
        let paths = format.title_paths();

        Self(match language {
            TitleLanguage::English => vec![paths.english, paths.romaji, paths.japanese],
            TitleLanguage::Romaji => vec![paths.romaji, paths.english, paths.japanese],
            TitleLanguage::Japanese => vec![paths.japanese, paths.romaji, paths.english],
        })
    }

    /// The title to show for an entry.
    pub fn of(&self, entry: &ListEntry) -> String {
        self.0
            .iter()
            .filter_map(|source| match source {
                Some(path) => lookup(&entry.data, path).as_str(),
                None => Some(entry.title.as_str()),
            })
            .map(str::trim)
            .find(|title| !title.is_empty())
            .unwrap_or(&entry.title)
            .to_owned()
    }

    /// The same choice as SQL, for ordering. The paths are constants of the formats, never user input.
    pub fn order(&self) -> db::Raw {
        let candidates = self
            .0
            .iter()
            .map(|source| match source {
                Some(path) => format!("NULLIF(TRIM(json_extract(data, '$.{path}')), '')"),
                None => "NULLIF(TRIM(title), '')".to_owned(),
            })
            .chain(["title".to_owned()])
            .collect::<Vec<_>>()
            .join(", ");

        db::raw!(AssertSqlSafe(format!("COALESCE({candidates}) COLLATE NOCASE")))
    }

    /// A search matches an entry by any of its titles, not only the one shown.
    pub fn matching(&self, pattern: &str) -> Vec<Condition> {
        let mut matches = vec![Condition::from(db::raw!("title LIKE {pattern} ESCAPE char(92)"))];

        for path in self.0.iter().flatten() {
            let path = format!("$.{path}");

            matches.push(Condition::from(db::raw!(
                "json_extract(data, {path}) LIKE {pattern} ESCAPE char(92)"
            )));
        }

        matches
    }
}
