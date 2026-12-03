use laravel::db::AnyTransaction;

pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("device_authorizations", |table| {
            table.id();
            table
                .foreign_id("provider_configuration_id")
                .constrained()
                .cascade_on_delete();
            table.foreign_id("connection_id").nullable().constrained().cascade_on_delete();
            table.text("device_code");
            table.string("user_code");
            table.string("verification_uri");
            table.string("verification_uri_complete").nullable();
            table.timestamp("expires_at");
            table.small_integer("polling_interval").unsigned().default(5);
            table.timestamp("next_poll_at").nullable();
            table.string("state").default("pending");
            table.timestamps();
            table.index(["state", "expires_at"]);
        })
        .await
}
