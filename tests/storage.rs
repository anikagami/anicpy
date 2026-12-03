use std::os::unix::fs::PermissionsExt;
use std::{fs, process};

use laravel::config::filesystems::DiskConfig;
use laravel::storage;
use laravel::testing::prelude::*;

#[laravel::test]
fn backups_and_logs_are_private_disks_without_a_mount(app: Application) {
    let disks = &app.config().filesystems.disks;

    for name in ["backups", "logs"] {
        let DiskConfig::Local(disk) = &disks[name] else {
            panic!("the {name} disk is not a local disk");
        };

        assert_eq!(disk.mount, None, "{name}");
        assert!(!disk.public, "{name}");
    }
}

#[laravel::test]
async fn files_on_the_backups_disk_are_owner_only(app: Application) -> laravel::Result<()> {
    let disk = storage::disk("backups")?;
    let directory = format!("storage-test-{}", process::id());
    let path = app
        .config()
        .app
        .storage_path("lists")
        .join(&directory)
        .join("archive.json.gz");

    disk.put(&format!("{directory}/archive.json.gz"), "bytes").await?;
    let mode = fs::metadata(&path)?.permissions().mode() & 0o777;
    disk.delete_directory(&directory).await?;

    assert_eq!(mode, 0o600);

    Ok(())
}
