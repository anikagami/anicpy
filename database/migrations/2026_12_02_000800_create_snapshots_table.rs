use laravel::db::AnyTransaction;

pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("snapshots", |table| {
            table.id();
            table.uuid("uuid").unique();
            table.foreign_id("connection_id").constrained().restrict_on_delete();
            table.string("media_type").default("anime");
            table.integer("version_number").unsigned();
            table.string("path").unique();
            table.string("content_hash").length(64);
            table.small_integer("hash_format_version").unsigned();
            table.string("file_checksum").length(64);
            table.big_integer("size_bytes").unsigned();
            table.integer("entry_count").unsigned();
            table.json("change_summary").nullable();
            table.timestamp("created_at");
            table.unique(["connection_id", "media_type", "version_number"]);
        })
        .await
}
