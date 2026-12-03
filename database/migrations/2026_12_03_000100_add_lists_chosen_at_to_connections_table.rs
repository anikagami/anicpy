use laravel::db::{self, AnyTransaction};

pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .alter("connections", |table| {
            table.timestamp("lists_chosen_at").nullable();
        })
        .await?;

    db::query!("UPDATE connections SET lists_chosen_at = created_at")
        .update()
        .await?;

    Ok(())
}
