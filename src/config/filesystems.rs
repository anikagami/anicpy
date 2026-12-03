use laravel::config::filesystems::{Filesystems, LocalDisk};
use laravel::config::{self, Env};

#[config::section]
fn filesystems(env: &Env) -> Filesystems {
    let mut filesystems = Filesystems::from_env(env);

    // Without a mount, neither disk is ever served over HTTP...
    filesystems
        .add_disk("backups", LocalDisk::new("storage/lists"))
        .add_disk("logs", LocalDisk::new("storage/logs"));

    filesystems
}
