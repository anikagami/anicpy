use std::time::Duration;

pub const ANICA_CLIENT_ID: &str = "1e74e468-586c-4634-af6a-5aaf2d85c825";

/// The release number, from the `VERSION` file at the repository root, which is built into the application.
pub const VERSION: &str = include_str!("../VERSION");

pub const HASH_FORMAT_VERSION: u32 = 3;
pub const SNAPSHOT_SCHEMA_VERSION: u32 = 3;

pub const INTERRUPTED_RUN_MESSAGE: &str =
    "The backup was interrupted before it finished, so nothing from it was stored.";
pub const DEAD_RUN_AFTER: Duration = Duration::from_secs(15 * 60);

pub const MANUAL_BACKUP_INTERVAL_AFTER_SUCCESS: Duration = Duration::from_secs(24 * 60 * 60);
pub const MANUAL_BACKUP_INTERVAL_AFTER_FAILURE: Duration = Duration::from_secs(5 * 60);

pub const BACKUP_LOCK_LEASE: Duration = Duration::from_secs(600);
pub const BACKUP_JOB_TIMEOUT: Duration = Duration::from_secs(300);

pub const BACKUP_BUSY_RELEASE: Duration = Duration::from_secs(5);

pub const RENEWAL_LOCK_LEASE: Duration = Duration::from_secs(60);
pub const RENEWAL_LOCK_WAIT: Duration = Duration::from_secs(30);
pub const MUST_RENEW_WITHIN: Duration = Duration::from_secs(300);

pub const DEVICE_POLL_LOCK_LEASE: Duration = Duration::from_secs(90);
pub const DEVICE_POLL_SLOW_DOWN: Duration = Duration::from_secs(5);

pub const SCHEDULER_HEARTBEAT_RECENT: Duration = Duration::from_secs(3 * 60);
pub const SCHEDULER_WATCH_REFRESH: Duration = Duration::from_secs(30);

/// How many months of synchronization history can be kept, and what is kept until a choice is made.
pub const HISTORY_MONTHS: [u32; 3] = [3, 4, 12];
pub const DEFAULT_HISTORY_MONTHS: u32 = 12;

pub const RANDOM_TIME_SPACING_MINUTES: u32 = 30;
pub const CHOSEN_TIME_SPACING_MINUTES: u32 = 10;

/// How many entries a page of a list can hold, and how many until a choice is made.
pub const LIST_PAGE_SIZES: [u32; 3] = [25, 50, 100];
pub const DEFAULT_LIST_PAGE_SIZE: u32 = 25;
/// Added and removed entries shown in a comparison before "and N more".
pub const COMPARISON_TITLE_CAP: usize = 200;
pub const SNAPSHOT_PAGE_SIZE: usize = 25;
pub const HISTORY_PAGE_SIZE: usize = 25;
pub const LOG_PAGE_SIZE: usize = 50;
pub const DASHBOARD_RECENT_RUNS: usize = 8;

pub const LOG_WINDOW_BYTES: u64 = 5 * 1024 * 1024;
pub const LOG_SUMMARY_CHARS: usize = 240;
pub const LOG_DETAILS_CHARS: usize = 20_000;

pub const ANICA_PAGE_SIZE: usize = 500;
pub const ANICA_MAX_PAGES: usize = 1000;
pub const MYANIMELIST_PAGE_SIZE: usize = 1000;
pub const MYANIMELIST_MAX_PAGES: usize = 200;
pub const ANILIST_CHUNK_SIZE: usize = 500;
pub const ANILIST_MAX_CHUNKS: usize = 400;

pub const ANILIST_RETRIEVAL_BUDGET: Duration = Duration::from_secs(180);
pub const ANILIST_REQUESTS_PER_MINUTE: u32 = 60;
