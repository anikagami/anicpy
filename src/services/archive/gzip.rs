//! Deterministic gzip: no stored name, a zero timestamp and deflate at level 9, so the same document always
//! compresses to the same bytes.

use std::io::{Read, Write};

use flate2::read::GzDecoder;
use flate2::write::GzEncoder;
use flate2::{Compression, GzBuilder};

/// Far above any real list (200,000 entries are a few hundred MB of JSON), well below a decompression bomb.
const MAX_DECOMPRESSED_BYTES: u64 = 1 << 30;

pub fn compress(bytes: &[u8]) -> Vec<u8> {
    let mut encoder: GzEncoder<Vec<u8>> = GzBuilder::new().mtime(0).write(Vec::new(), Compression::best());

    encoder.write_all(bytes).expect("writing to memory cannot fail");
    encoder.finish().expect("writing to memory cannot fail")
}

/// `None` unless `bytes` is a complete gzip member whose checksum and length match.
pub fn decompress(bytes: &[u8]) -> Option<Vec<u8>> {
    let mut decompressed = Vec::new();
    let read = GzDecoder::new(bytes)
        .take(MAX_DECOMPRESSED_BYTES + 1)
        .read_to_end(&mut decompressed)
        .ok()?;

    (read as u64 <= MAX_DECOMPRESSED_BYTES).then_some(decompressed)
}
