from __future__ import annotations

from celery import Celery
from app.config import get_settings

settings = get_settings()

celery_app = Celery(
    "yourgold2cash",
    broker=settings.celery_broker_url,
    backend=settings.celery_result_backend,
    include=["app.workers.tasks"],
)

celery_app.conf.update(
    task_serializer="json",
    result_serializer="json",
    accept_content=["json"],
    timezone=settings.app_timezone,
    enable_utc=True,
    task_track_started=True,
    broker_connection_retry_on_startup=True,
    beat_schedule={
        "refresh-metal-rates-every-5m": {
            "task": "app.workers.tasks.refresh_rates_task",
            "schedule": 300.0,
        },
        "poll-approved-sources-every-15m": {
            "task": "app.workers.tasks.poll_sources_task",
            "schedule": 900.0,
        },
    },
)
