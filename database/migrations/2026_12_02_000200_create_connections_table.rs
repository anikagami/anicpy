use laravel::db::AnyTransaction;

pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("connections", |table| {
            table.id();
            table.uuid("uuid").unique();
            table.string("provider");
            table.string("provider_user_id");
            table.string("username");
            table.string("display_name").nullable();
            table.string("status").default("connected");
            table.string("schedule").default("weekly");
            table.string("schedule_time").length(5);
            table.string("schedule_timezone").nullable();
            table.integer("retention_keep_last").unsigned().nullable();
            table.integer("retention_max_age_days").unsigned().nullable();
            table.timestamp("next_backup_at").nullable();
            table.timestamp("last_synced_at").nullable();
            table.timestamp("last_changed_at").nullable();
            table.timestamps();
            table.unique(["provider", "provider_user_id"]);
            table.index(["status", "next_backup_at"]);
        })
        .await
}
