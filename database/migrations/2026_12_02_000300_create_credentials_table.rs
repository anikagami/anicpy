use laravel::db::AnyTransaction;

pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("credentials", |table| {
            table.id();
            table.foreign_id("connection_id").unique().constrained().cascade_on_delete();
            table.string("authentication_type");
            table.text("token");
            table.text("refresh_token").nullable();
            table.timestamp("expires_at").nullable();
            table.json("scopes").nullable();
            table.text("metadata").nullable();
            table.timestamps();
        })
        .await
}
