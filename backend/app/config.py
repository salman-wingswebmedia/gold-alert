from __future__ import annotations

import os
import secrets
from pathlib import Path
from functools import lru_cache
from cryptography.fernet import Fernet
from pydantic_settings import BaseSettings, SettingsConfigDict


BASE_DIR = Path(__file__).resolve().parent.parent
STORAGE_DIR = BASE_DIR / "storage"
STORAGE_DIR.mkdir(parents=True, exist_ok=True)


def _load_or_create_secret(filename: str, generator) -> str:
    path = STORAGE_DIR / filename
    if path.exists():
        val = path.read_text(encoding="utf-8").strip()
        if val:
            return val
    val = generator()
    path.write_text(val, encoding="utf-8")
    return val


class Settings(BaseSettings):
    app_name: str = "YourGold2Cash — The Gold Exchange Arbitrage & Pricing"
    app_env: str = "development"
    app_timezone: str = "Europe/London"
    cors_origins: str = "http://localhost:3000,http://127.0.0.1:3000"

    jwt_secret_key: str = ""
    encryption_key: str = ""
    jwt_algorithm: str = "HS256"
    jwt_expire_minutes: int = 480  # 8 hours

    database_url: str = "postgresql+psycopg://postgres:postgres@127.0.0.1:5432/gold_alert"
    redis_url: str = "redis://127.0.0.1:6379/0"
    celery_broker_url: str = "redis://127.0.0.1:6379/0"
    celery_result_backend: str = "redis://127.0.0.1:6379/1"

    model_config = SettingsConfigDict(
        env_file=str(BASE_DIR / ".env"),
        env_file_encoding="utf-8",
        extra="ignore",
    )

    @property
    def cors_origin_list(self) -> list[str]:
        return [o.strip() for o in self.cors_origins.split(",") if o.strip()]

    @property
    def effective_jwt_secret(self) -> str:
        if self.jwt_secret_key:
            return self.jwt_secret_key
        return _load_or_create_secret("jwt.key", lambda: secrets.token_urlsafe(48))

    @property
    def effective_encryption_key(self) -> bytes:
        if self.encryption_key:
            return self.encryption_key.encode("utf-8")
        key_str = _load_or_create_secret("fernet.key", lambda: Fernet.generate_key().decode("utf-8"))
        return key_str.encode("utf-8")


@lru_cache
def get_settings() -> Settings:
    return Settings()
