use laravel::db::{self, AnyTransaction, values};

use crate::constants::ANICA_CLIENT_ID;

pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("provider_configurations", |table| {
            table.id();
            table.string("provider").unique();
            table.string("client_id").nullable();
            table.text("client_secret").nullable();
            table.string("callback_url").nullable();
            table.timestamps();
        })
        .await?;

    let now = laravel::now();

    db::table("provider_configurations")
        .insert_or_ignore([values! {
            provider: "anica",
            client_id: ANICA_CLIENT_ID,
            created_at: &now,
            updated_at: &now,
        }])
        .await?;

    Ok(())
}
