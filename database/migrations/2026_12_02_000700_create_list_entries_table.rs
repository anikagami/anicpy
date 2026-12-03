use laravel::db::AnyTransaction;

pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("list_entries", |table| {
            table.id();
            table.foreign_id("list_version_id").constrained().cascade_on_delete();
            table.string("provider_media_id");
            table.string("title");
            table.string("entry_hash").length(64);
            table.json("data");
            table.unique(["list_version_id", "provider_media_id"]);
            table.index(["list_version_id", "title"]);
        })
        .await
}
