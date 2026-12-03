use laravel::db::AnyTransaction;

pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("connection_lists", |table| {
            table.id();
            table.foreign_id("connection_id").constrained().cascade_on_delete();
            table.string("media_type");
            table.boolean("enabled").default(true);
            table
                .foreign_id("current_version_id")
                .nullable()
                .references("list_versions")
                .null_on_delete();
            table
                .foreign_id("previous_version_id")
                .nullable()
                .references("list_versions")
                .null_on_delete();
            table.timestamp("last_synced_at").nullable();
            table.timestamp("last_changed_at").nullable();
            table.unique(["connection_id", "media_type"]);
        })
        .await
}
