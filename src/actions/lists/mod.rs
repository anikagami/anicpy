//! Browsing the current backed-up list of a connection, served from the local database. Spec:
//! `docu/routes/lists.md`.

mod browse;
mod details;
mod display;
mod titles;

pub use browse::{Browse, Columns, EntryRow, ListParams, State, entries_page};
pub use details::{EntryDetails, Fact, entry_details};
pub use display::{display_value, field_label};
