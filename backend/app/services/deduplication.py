from __future__ import annotations

import hashlib
import re
from sqlalchemy.orm import Session
from app.models import Listing


def compute_dedup_hash(title: str, seller: str | None, ask_native: float, carat: str | None, weight_g: float | None) -> str:
    norm_title = " ".join(re.sub(r"[^a-z0-9]+", " ", title.lower()).split())
    norm_seller = (seller or "").strip().lower()
    w_str = f"{weight_g:.2f}" if weight_g is not None else ""
    sig = f"{norm_title}|{norm_seller}|{ask_native:.2f}|{carat or ''}|{w_str}"
    return hashlib.sha256(sig.encode("utf-8")).hexdigest()


def has_duplicate_alert(db: Session, dedup_hash: str, exclude_id: int = 0) -> bool:
    cnt = (
        db.query(Listing)
        .filter(Listing.dedup_hash == dedup_hash, Listing.alert_sent.is_(True), Listing.id != exclude_id)
        .count()
    )
    return cnt > 0
