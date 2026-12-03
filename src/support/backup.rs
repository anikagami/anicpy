use laravel::{Enum, db};
use serde::{Deserialize, Serialize};

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
pub enum BackupSchedule {
    #[serde(rename = "manual")]
    Manual,
    #[serde(rename = "weekly")]
    Weekly,
    #[serde(rename = "every_2_weeks")]
    EveryTwoWeeks,
    #[serde(rename = "monthly")]
    Monthly,
}

impl BackupSchedule {
    pub const fn interval_days(self) -> Option<u32> {
        match self {
            Self::Manual => None,
            Self::Weekly => Some(7),
            Self::EveryTwoWeeks => Some(14),
            Self::Monthly => Some(30),
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Manual => "Manual only",
            Self::Weekly => "Weekly",
            Self::EveryTwoWeeks => "Every two weeks",
            Self::Monthly => "Monthly (every 30 days)",
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum Trigger {
    Manual,
    Scheduled,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum RunStatus {
    Running,
    Completed,
    Failed,
}

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize, db::Json)]
pub struct ChangeSummary {
    pub added: u32,
    pub removed: u32,
    pub updated: u32,
}
