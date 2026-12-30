"""Application settings for the event server, loaded from environment / .env."""
from functools import lru_cache

from pydantic_settings import BaseSettings, SettingsConfigDict


class Settings(BaseSettings):
    model_config = SettingsConfigDict(
        env_file=".env", env_file_encoding="utf-8", extra="ignore"
    )

    app_name: str = "ads-tracking-toolkit-event-server"
    environment: str = "development"
    log_level: str = "INFO"

    # Storage
    database_url: str = "sqlite+aiosqlite:///./events.db"

    # Shared secret expected in the X-ATT-Secret header (empty = disabled in dev)
    event_server_secret: str = ""

    # ------------------------------------------------------------------
    # Meta Conversions API
    # ------------------------------------------------------------------
    meta_pixel_id: str = ""
    meta_capi_token: str = ""
    meta_api_version: str = "v21.0"
    meta_test_event_code: str = ""

    # ------------------------------------------------------------------
    # Google Ads Enhanced Conversions
    # ------------------------------------------------------------------
    google_ads_developer_token: str = ""
    google_ads_client_id: str = ""
    google_ads_client_secret: str = ""
    google_ads_refresh_token: str = ""
    google_ads_customer_id: str = ""
    google_ads_conversion_action_id: str = ""
    google_ads_login_customer_id: str = ""
    google_ads_api_version: str = "v17"
    # Optional comma-separated allow-list, e.g. "Purchase,Lead". Empty = all events.
    google_conversion_events: str = ""

    # ------------------------------------------------------------------
    # Delivery / retry behaviour
    # ------------------------------------------------------------------
    request_timeout_seconds: float = 10.0
    max_retries: int = 3
    retry_base_delay_seconds: float = 0.5
    dedup_ttl_seconds: int = 86_400

    # Comma separated list of allowed CORS origins ("*" allows all)
    cors_origins: str = "*"

    @property
    def meta_configured(self) -> bool:
        return bool(self.meta_pixel_id and self.meta_capi_token)

    @property
    def google_configured(self) -> bool:
        return bool(
            self.google_ads_developer_token
            and self.google_ads_client_id
            and self.google_ads_client_secret
            and self.google_ads_refresh_token
            and self.google_ads_customer_id
            and self.google_ads_conversion_action_id
        )


@lru_cache
def get_settings() -> Settings:
    return Settings()
