use laravel::inertia;
use serde::Serialize;
use serde_json::json;

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ToastKind {
    Success,
    Warning,
    Danger,
}

/// Shown once by the layout on the next page, and not again when the browser goes back to it...
pub fn flash_toast(kind: ToastKind, message: impl Into<String>) -> laravel::Result<()> {
    inertia::flash("toast", json!({ "kind": kind, "message": message.into() }))
}
