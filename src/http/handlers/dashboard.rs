use laravel::inertia::{self, Page, props};
use laravel::task;

use crate::actions::dashboard::{Stats, accounts, recent_runs, scheduler};

#[laravel::auth::page(home)]
pub async fn show() -> laravel::Result<Page> {
    let (accounts, recent_runs, scheduler) = task::try_join!(accounts(), recent_runs(), scheduler())?;
    let stats = Stats::load(&accounts).await?;

    Ok(inertia::render(
        "Dashboard",
        props! {
            stats => stats,
            scheduler => scheduler,
            accounts => accounts,
            recentRuns => recent_runs,
        },
    ))
}
