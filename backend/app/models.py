from __future__ import annotations

from datetime import datetime, timezone
from sqlalchemy import (
    Boolean,
    DateTime,
    Float,
    ForeignKey,
    Integer,
    String,
    Text,
    UniqueConstraint,
)
from sqlalchemy.orm import Mapped, mapped_column, relationship
from app.database import Base


def utcnow() -> datetime:
    return datetime.now(timezone.utc)


class User(Base):
    __tablename__ = "users"

    id: Mapped[int] = mapped_column(Integer, primary_key=True, index=True)
    name: Mapped[str] = mapped_column(String(120), nullable=False)
    email: Mapped[str] = mapped_column(String(190), unique=True, nullable=False, index=True)
    password_hash: Mapped[str] = mapped_column(String(255), nullable=False)
    role: Mapped[str] = mapped_column(String(20), nullable=False, default="staff")  # admin | staff
    mfa_enabled: Mapped[bool] = mapped_column(Boolean, default=False, nullable=False)
    mfa_secret_enc: Mapped[str | None] = mapped_column(Text, nullable=True)
    mfa_recovery_codes_hash: Mapped[str | None] = mapped_column(Text, nullable=True)
    allowed_ips: Mapped[str | None] = mapped_column(Text, nullable=True)
    is_active: Mapped[bool] = mapped_column(Boolean, default=True, nullable=False)
    token_version: Mapped[int] = mapped_column(Integer, default=1, nullable=False)
    failed_login_attempts: Mapped[int] = mapped_column(Integer, default=0, nullable=False)
    locked_until: Mapped[datetime | None] = mapped_column(DateTime(timezone=True), nullable=True)
    last_login_at: Mapped[datetime | None] = mapped_column(DateTime(timezone=True), nullable=True)
    last_login_ip: Mapped[str | None] = mapped_column(String(64), nullable=True)
    created_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, nullable=False)
    updated_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, onupdate=utcnow, nullable=False)


class SystemSetting(Base):
    __tablename__ = "system_settings"

    setting_key: Mapped[str] = mapped_column(String(100), primary_key=True)
    setting_value: Mapped[str | None] = mapped_column(Text, nullable=True)
    is_secret: Mapped[bool] = mapped_column(Boolean, default=False, nullable=False)
    value_type: Mapped[str] = mapped_column(String(20), default="string", nullable=False)
    description: Mapped[str | None] = mapped_column(String(255), nullable=True)
    updated_by: Mapped[int | None] = mapped_column(ForeignKey("users.id", ondelete="SET NULL"), nullable=True)
    updated_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, onupdate=utcnow, nullable=False)


class MetalRateHistory(Base):
    __tablename__ = "metal_rate_history"

    id: Mapped[int] = mapped_column(Integer, primary_key=True, index=True)
    provider: Mapped[str] = mapped_column(String(80), nullable=False, index=True)
    base_currency: Mapped[str] = mapped_column(String(3), default="GBP", nullable=False)
    xau_gbp_oz: Mapped[float] = mapped_column(Float, nullable=False)
    xag_gbp_oz: Mapped[float] = mapped_column(Float, nullable=False)
    xpt_gbp_oz: Mapped[float] = mapped_column(Float, nullable=False)
    xpd_gbp_oz: Mapped[float] = mapped_column(Float, nullable=False)
    xau_gbp_g: Mapped[float] = mapped_column(Float, nullable=False)
    xag_gbp_g: Mapped[float] = mapped_column(Float, nullable=False)
    xpt_gbp_g: Mapped[float] = mapped_column(Float, nullable=False)
    xpd_gbp_g: Mapped[float] = mapped_column(Float, nullable=False)
    gbp_usd: Mapped[float] = mapped_column(Float, nullable=False)
    gbp_eur: Mapped[float] = mapped_column(Float, nullable=False)
    carat_9_gbp_g: Mapped[float] = mapped_column(Float, nullable=False)
    carat_14_gbp_g: Mapped[float] = mapped_column(Float, nullable=False)
    carat_18_gbp_g: Mapped[float] = mapped_column(Float, nullable=False)
    carat_21_gbp_g: Mapped[float] = mapped_column(Float, nullable=False)
    carat_22_gbp_g: Mapped[float] = mapped_column(Float, nullable=False)
    carat_24_gbp_g: Mapped[float] = mapped_column(Float, nullable=False)
    is_simulated: Mapped[bool] = mapped_column(Boolean, default=False, nullable=False)
    status: Mapped[str] = mapped_column(String(20), default="ok", nullable=False)
    error_message: Mapped[str | None] = mapped_column(Text, nullable=True)
    raw_payload: Mapped[str | None] = mapped_column(Text, nullable=True)
    fetched_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, nullable=False, index=True)


class Refiner(Base):
    __tablename__ = "refiners"

    id: Mapped[int] = mapped_column(Integer, primary_key=True)
    name: Mapped[str] = mapped_column(String(120), nullable=False)
    code: Mapped[str] = mapped_column(String(50), unique=True, nullable=False)
    is_default: Mapped[bool] = mapped_column(Boolean, default=False, nullable=False)
    is_active: Mapped[bool] = mapped_column(Boolean, default=True, nullable=False)
    notes: Mapped[str | None] = mapped_column(Text, nullable=True)
    created_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, nullable=False)

    rules: Mapped[list[RefinerPayoutRule]] = relationship(back_populates="refiner", cascade="all, delete-orphan")


class RefinerPayoutRule(Base):
    __tablename__ = "refiner_payout_rules"
    __table_args__ = (UniqueConstraint("refiner_id", "metal", "carat", name="uq_refiner_metal_carat"),)

    id: Mapped[int] = mapped_column(Integer, primary_key=True)
    refiner_id: Mapped[int] = mapped_column(ForeignKey("refiners.id", ondelete="CASCADE"), nullable=False)
    metal: Mapped[str] = mapped_column(String(8), default="XAU", nullable=False)
    carat: Mapped[str] = mapped_column(String(16), nullable=False)
    payout_pct: Mapped[float] = mapped_column(Float, nullable=False)
    testing_fee_gbp: Mapped[float] = mapped_column(Float, default=0.0, nullable=False)
    updated_by: Mapped[int | None] = mapped_column(ForeignKey("users.id", ondelete="SET NULL"), nullable=True)
    updated_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, onupdate=utcnow, nullable=False)

    refiner: Mapped[Refiner] = relationship(back_populates="rules")


class Source(Base):
    __tablename__ = "sources"

    id: Mapped[int] = mapped_column(Integer, primary_key=True)
    code: Mapped[str] = mapped_column(String(60), unique=True, nullable=False)
    name: Mapped[str] = mapped_column(String(120), nullable=False)
    website_url: Mapped[str] = mapped_column(String(255), nullable=False)
    country_site: Mapped[str] = mapped_column(String(32), default="UK", nullable=False)
    integration_type: Mapped[str] = mapped_column(String(40), nullable=False)  # official_api | partner_feed | playwright_authorized | candidate_restricted
    permission_status: Mapped[str] = mapped_column(String(40), nullable=False)  # approved | partner_required | pending_approval | restricted_by_terms
    is_enabled: Mapped[bool] = mapped_column(Boolean, default=False, nullable=False)
    search_terms_json: Mapped[str | None] = mapped_column(Text, nullable=True)
    rate_limit_rpm: Mapped[int] = mapped_column(Integer, default=30, nullable=False)
    default_buyer_premium_pct: Mapped[float] = mapped_column(Float, default=0.0, nullable=False)
    default_tax_pct: Mapped[float] = mapped_column(Float, default=0.0, nullable=False)
    compliance_notes: Mapped[str | None] = mapped_column(Text, nullable=True)
    last_run_at: Mapped[datetime | None] = mapped_column(DateTime(timezone=True), nullable=True)
    last_status: Mapped[str] = mapped_column(String(20), default="never", nullable=False)
    last_error: Mapped[str | None] = mapped_column(Text, nullable=True)
    listings_total: Mapped[int] = mapped_column(Integer, default=0, nullable=False)
    created_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, nullable=False)
    updated_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, onupdate=utcnow, nullable=False)


class Listing(Base):
    __tablename__ = "listings"
    __table_args__ = (UniqueConstraint("source_id", "external_listing_id", name="uq_source_external_listing"),)

    id: Mapped[int] = mapped_column(Integer, primary_key=True, index=True)
    source_id: Mapped[int] = mapped_column(ForeignKey("sources.id", ondelete="CASCADE"), nullable=False, index=True)
    external_listing_id: Mapped[str] = mapped_column(String(120), nullable=False)
    lot_number: Mapped[str | None] = mapped_column(String(60), nullable=True)
    dedup_hash: Mapped[str] = mapped_column(String(64), nullable=False, index=True)
    seller_or_house: Mapped[str | None] = mapped_column(String(160), nullable=True)
    title: Mapped[str] = mapped_column(String(500), nullable=False)
    description: Mapped[str | None] = mapped_column(Text, nullable=True)
    listing_url: Mapped[str | None] = mapped_column(String(1000), nullable=True)
    image_url: Mapped[str | None] = mapped_column(String(1000), nullable=True)
    extra_images_json: Mapped[str | None] = mapped_column(Text, nullable=True)
    category: Mapped[str | None] = mapped_column(String(120), nullable=True)
    availability_status: Mapped[str] = mapped_column(String(20), default="active", nullable=False, index=True)
    auction_end_time: Mapped[datetime | None] = mapped_column(DateTime(timezone=True), nullable=True)
    quantity: Mapped[int] = mapped_column(Integer, default=1, nullable=False)

    native_currency: Mapped[str] = mapped_column(String(3), default="GBP", nullable=False)
    ask_price_native: Mapped[float] = mapped_column(Float, default=0.0, nullable=False)
    shipping_native: Mapped[float] = mapped_column(Float, default=0.0, nullable=False)
    buyer_premium_native: Mapped[float] = mapped_column(Float, default=0.0, nullable=False)
    taxes_native: Mapped[float] = mapped_column(Float, default=0.0, nullable=False)

    ask_price_gbp: Mapped[float] = mapped_column(Float, default=0.0, nullable=False)
    shipping_gbp: Mapped[float] = mapped_column(Float, default=0.0, nullable=False)
    buyer_premium_gbp: Mapped[float] = mapped_column(Float, default=0.0, nullable=False)
    taxes_gbp: Mapped[float] = mapped_column(Float, default=0.0, nullable=False)
    testing_refining_cost_gbp: Mapped[float] = mapped_column(Float, default=0.0, nullable=False)
    other_costs_gbp: Mapped[float] = mapped_column(Float, default=0.0, nullable=False)

    stated_carat: Mapped[str | None] = mapped_column(String(16), nullable=True)
    fineness_mark: Mapped[str | None] = mapped_column(String(32), nullable=True)
    purity_fraction: Mapped[float | None] = mapped_column(Float, nullable=True)
    gross_weight_g: Mapped[float | None] = mapped_column(Float, nullable=True)
    stone_deduction_g: Mapped[float] = mapped_column(Float, default=0.0, nullable=False)
    net_gold_weight_g: Mapped[float | None] = mapped_column(Float, nullable=True)
    purity_evidence: Mapped[str | None] = mapped_column(String(500), nullable=True)
    weight_evidence: Mapped[str | None] = mapped_column(String(500), nullable=True)

    confidence_status: Mapped[str] = mapped_column(String(24), default="manual_review", nullable=False, index=True)
    confidence_score: Mapped[int] = mapped_column(Integer, default=0, nullable=False)
    is_plated_suspect: Mapped[bool] = mapped_column(Boolean, default=False, nullable=False)
    plated_flags_json: Mapped[str | None] = mapped_column(Text, nullable=True)
    has_non_gold_components: Mapped[bool] = mapped_column(Boolean, default=False, nullable=False)
    non_gold_flags_json: Mapped[str | None] = mapped_column(Text, nullable=True)
    review_reasons_json: Mapped[str | None] = mapped_column(Text, nullable=True)

    fine_gold_grams: Mapped[float | None] = mapped_column(Float, nullable=True)
    melt_value_gbp: Mapped[float | None] = mapped_column(Float, nullable=True)
    refiner_id: Mapped[int | None] = mapped_column(ForeignKey("refiners.id", ondelete="SET NULL"), nullable=True)
    refiner_payout_pct: Mapped[float | None] = mapped_column(Float, nullable=True)
    estimated_payout_gbp: Mapped[float | None] = mapped_column(Float, nullable=True)
    total_cost_gbp: Mapped[float | None] = mapped_column(Float, nullable=True)
    estimated_profit_gbp: Mapped[float | None] = mapped_column(Float, nullable=True, index=True)
    margin_pct: Mapped[float | None] = mapped_column(Float, nullable=True)
    rate_snapshot_id: Mapped[int | None] = mapped_column(ForeignKey("metal_rate_history.id", ondelete="SET NULL"), nullable=True)

    workflow_status: Mapped[str] = mapped_column(String(24), default="new", nullable=False, index=True)
    is_manually_overridden: Mapped[bool] = mapped_column(Boolean, default=False, nullable=False)
    staff_notes: Mapped[str | None] = mapped_column(Text, nullable=True)
    purchased_price_gbp: Mapped[float | None] = mapped_column(Float, nullable=True)
    purchased_at: Mapped[datetime | None] = mapped_column(DateTime(timezone=True), nullable=True)
    alert_sent: Mapped[bool] = mapped_column(Boolean, default=False, nullable=False)
    alert_sent_at: Mapped[datetime | None] = mapped_column(DateTime(timezone=True), nullable=True)

    first_seen_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, nullable=False)
    last_seen_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, nullable=False)
    last_checked_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, nullable=False)


class DealOverride(Base):
    __tablename__ = "deal_overrides"

    id: Mapped[int] = mapped_column(Integer, primary_key=True)
    listing_id: Mapped[int] = mapped_column(ForeignKey("listings.id", ondelete="CASCADE"), nullable=False, index=True)
    user_id: Mapped[int] = mapped_column(ForeignKey("users.id", ondelete="CASCADE"), nullable=False)
    field_changes_json: Mapped[str] = mapped_column(Text, nullable=False)
    reason: Mapped[str | None] = mapped_column(String(500), nullable=True)
    created_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, nullable=False)


class AlertLog(Base):
    __tablename__ = "alert_logs"

    id: Mapped[int] = mapped_column(Integer, primary_key=True)
    listing_id: Mapped[int | None] = mapped_column(ForeignKey("listings.id", ondelete="SET NULL"), nullable=True)
    channel: Mapped[str] = mapped_column(String(20), default="telegram", nullable=False)
    recipient: Mapped[str | None] = mapped_column(String(120), nullable=True)
    message_text: Mapped[str] = mapped_column(Text, nullable=False)
    profit_gbp_at_alert: Mapped[float | None] = mapped_column(Float, nullable=True)
    margin_pct_at_alert: Mapped[float | None] = mapped_column(Float, nullable=True)
    delivery_status: Mapped[str] = mapped_column(String(20), nullable=False)
    provider_response: Mapped[str | None] = mapped_column(Text, nullable=True)
    created_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, nullable=False, index=True)


class ScraperRun(Base):
    __tablename__ = "scraper_runs"

    id: Mapped[int] = mapped_column(Integer, primary_key=True)
    source_id: Mapped[int | None] = mapped_column(ForeignKey("sources.id", ondelete="SET NULL"), nullable=True)
    run_type: Mapped[str] = mapped_column(String(30), default="manual", nullable=False)
    triggered_by: Mapped[int | None] = mapped_column(ForeignKey("users.id", ondelete="SET NULL"), nullable=True)
    status: Mapped[str] = mapped_column(String(20), default="running", nullable=False)
    listings_fetched: Mapped[int] = mapped_column(Integer, default=0, nullable=False)
    listings_created: Mapped[int] = mapped_column(Integer, default=0, nullable=False)
    listings_updated: Mapped[int] = mapped_column(Integer, default=0, nullable=False)
    alerts_triggered: Mapped[int] = mapped_column(Integer, default=0, nullable=False)
    duration_ms: Mapped[int] = mapped_column(Integer, default=0, nullable=False)
    rate_limit_remaining: Mapped[int | None] = mapped_column(Integer, nullable=True)
    error_message: Mapped[str | None] = mapped_column(Text, nullable=True)
    started_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, nullable=False, index=True)
    finished_at: Mapped[datetime | None] = mapped_column(DateTime(timezone=True), nullable=True)


class AuditLog(Base):
    __tablename__ = "audit_logs"

    id: Mapped[int] = mapped_column(Integer, primary_key=True)
    user_id: Mapped[int | None] = mapped_column(ForeignKey("users.id", ondelete="SET NULL"), nullable=True)
    user_email: Mapped[str | None] = mapped_column(String(190), nullable=True)
    action: Mapped[str] = mapped_column(String(100), nullable=False, index=True)
    entity_type: Mapped[str | None] = mapped_column(String(80), nullable=True)
    entity_id: Mapped[str | None] = mapped_column(String(80), nullable=True)
    ip_address: Mapped[str | None] = mapped_column(String(64), nullable=True)
    user_agent: Mapped[str | None] = mapped_column(String(255), nullable=True)
    details_json: Mapped[str | None] = mapped_column(Text, nullable=True)
    created_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, nullable=False, index=True)
