# Compiles on the build machine for every platform, with Zig as the cross linker, so arm64 never runs under QEMU.
FROM --platform=$BUILDPLATFORM ghcr.io/rust-cross/cargo-zigbuild:0.24.1 AS backend
WORKDIR /build

# The image's own Rust is older than the 1.99 that Cargo.toml requires.
ENV RUSTUP_TOOLCHAIN=1.100.1 CARGO_PROFILE_RELEASE_STRIP=symbols
RUN rustup toolchain install "$RUSTUP_TOOLCHAIN" --profile minimal \
    --target x86_64-unknown-linux-musl --target aarch64-unknown-linux-musl

COPY Cargo.toml Cargo.lock build.rs VERSION ./
COPY database ./database
COPY src ./src

ARG TARGETARCH
RUN --mount=type=cache,target=/usr/local/cargo/registry \
    --mount=type=cache,id=anicpy-zigbuild-${TARGETARCH},target=/build/target \
    --mount=type=cache,target=/root/.cache \
    case "$TARGETARCH" in \
        amd64) target=x86_64-unknown-linux-musl ;; \
        arm64) target=aarch64-unknown-linux-musl ;; \
        *) echo "Unsupported architecture: $TARGETARCH" >&2; exit 1 ;; \
    esac \
    && cargo zigbuild --locked --release --target "$target" --bin anicpy-rust \
    && cp "target/$target/release/anicpy-rust" /anicpy


FROM --platform=$BUILDPLATFORM node:24-bookworm-slim AS frontend
WORKDIR /app
COPY package.json package-lock.json ./
RUN --mount=type=cache,target=/root/.npm npm ci --no-audit --no-fund
COPY tsconfig.json vite.config.ts ./
COPY resources ./resources
COPY public ./public
RUN npm run build


FROM alpine:3.23
LABEL org.opencontainers.image.source="https://github.com/anikagami/anicpy" \
      org.opencontainers.image.title="anicpy" \
      org.opencontainers.image.description="Self-hosted anime and manga list backups"

RUN apk add --no-cache ca-certificates s6-overlay tzdata \
    && addgroup -g 33 anicpy && adduser -D -H -u 33 -G anicpy anicpy
WORKDIR /app
COPY --from=backend /anicpy ./anicpy
COPY --from=frontend /app/public ./public
COPY resources/views ./resources/views
COPY docker/s6-overlay/s6-rc.d/ /etc/s6-overlay/s6-rc.d/
COPY docker/s6-overlay/user-bundles.d/user/contents.d/ /etc/s6-overlay/s6-rc.d/user/contents.d/
COPY docker/*.sh docker/banner.txt ./docker/

ENV APP_ENV=production \
    APP_DEBUG=false \
    APP_NAME=anicpy \
    SERVER_HOST=0.0.0.0 \
    SERVER_PORT=8000 \
    DB_CONNECTION=sqlite \
    DB_DATABASE=/app/storage/database.sqlite \
    SESSION_DRIVER=database \
    CACHE_STORE=database \
    QUEUE_CONNECTION=database \
    INERTIA_SSR=false \
    TRUSTED_PROXIES="*" \
    S6_VERBOSITY=1 \
    S6_BEHAVIOUR_IF_STAGE2_FAILS=2 \
    S6_SERVICES_GRACETIME=25000 \
    PATH="/command:/app:${PATH}"

# mimalloc waits a second before returning freed memory, which kept the container's memory high after every backup.
ENV MIMALLOC_PURGE_DELAY=0

VOLUME ["/app/storage"]
EXPOSE 8000
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD wget -q -T 3 -O /dev/null http://127.0.0.1:8000/up || exit 1
ENTRYPOINT ["/init"]
