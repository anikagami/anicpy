use laravel::db::AnyTransaction;

pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("list_versions", |table| {
            table.id();
            table.uuid("uuid").unique();
            table.foreign_id("connection_id").constrained().cascade_on_delete();
            table.string("media_type").default("anime");
            table.integer("version_number").unsigned();
            table.string("content_hash").length(64);
            table.small_integer("hash_format_version").unsigned();
            table.integer("entry_count").unsigned();
            table.json("change_summary").nullable();
            table.timestamp("created_at");
            table.unique(["connection_id", "media_type", "version_number"]);
        })
        .await
}
