use laravel::db::AnyTransaction;

pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("backup_runs", |table| {
            table.id();
            table.foreign_id("connection_id").constrained().restrict_on_delete();
            table.string("media_type").default("anime");
            table.string("trigger");
            table.string("status").default("running");
            table.foreign_id("snapshot_id").nullable().constrained().null_on_delete();
            table.integer("added_count").unsigned().default(0);
            table.integer("removed_count").unsigned().default(0);
            table.integer("updated_count").unsigned().default(0);
            table.timestamp("started_at");
            table.timestamp("finished_at").nullable();
            table.text("error").nullable();
            table.index(["connection_id", "started_at"]);
            table.index(["connection_id", "media_type"]);
            table.index("status");
        })
        .await
}
