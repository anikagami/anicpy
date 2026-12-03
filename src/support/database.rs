use laravel::db::{self, AnyTransaction};

const ATTEMPTS: u32 = 3;

/// Run a transaction that reads before it writes, the way registration, promotion and claims do.
///
/// SQLite begins transactions deferred, and a deferred transaction that reads first fails at once when it
/// then tries to write while another connection is writing: the busy timeout only applies to a connection
/// that holds no lock yet, and the retries of `transaction_with_attempts` have no backoff. Writing first takes
/// the write lock up front, so contended transactions queue behind the busy timeout instead of failing.
pub async fn write_transaction<T, F>(callback: F) -> laravel::Result<T>
where
    F: AsyncFnOnce(&mut AnyTransaction<'_>) -> laravel::Result<T> + Clone,
{
    db::transaction_with_attempts(ATTEMPTS, async move |tx| {
        // A write that matches no row still takes the write lock, and `migrations` always exists...
        db::query!("DELETE FROM migrations WHERE 0").delete().await?;

        callback(tx).await
    })
    .await
}
