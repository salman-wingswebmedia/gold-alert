from __future__ import annotations

import re
from typing import Annotated, Any
from pydantic import AfterValidator, BaseModel, Field

_EMAIL_RE = re.compile(r"^[^@\s]+@[^@\s]+\.[^@\s]+$")


def _validate_work_email(v: str) -> str:
    clean = v.strip().lower()
    if not _EMAIL_RE.match(clean):
        raise ValueError("Invalid email address format.")
    return clean


WorkEmail = Annotated[str, AfterValidator(_validate_work_email)]


class LoginRequest(BaseModel):
    email: WorkEmail
    password: str


class MfaVerifyRequest(BaseModel):
    mfa_token: str
    code: str


class MfaConfirmRequest(BaseModel):
    code: str


class MfaDisableRequest(BaseModel):
    password: str


class ChangePasswordRequest(BaseModel):
    current_password: str
    new_password: str = Field(min_length=8)


class QuickCalcRequest(BaseModel):
    stated_carat: str = "18ct"
    gross_weight_g: float = 20.0
    stone_deduction_g: float = 0.0
    ask_price: float = 800.0
    currency: str = "GBP"
    buyer_premium_pct: float = 0.0
    shipping: float = 0.0
    taxes: float = 0.0
    testing_cost_gbp: float = 0.0
    other_costs_gbp: float = 0.0
    refiner_id: int | None = None
    payout_pct: float | None = None


class DealOverrideRequest(BaseModel):
    stated_carat: str | None = None
    gross_weight_g: float | None = None
    stone_deduction_g: float | None = None
    net_gold_weight_g: float | None = None
    shipping_gbp: float | None = None
    buyer_premium_gbp: float | None = None
    taxes_gbp: float | None = None
    testing_refining_cost_gbp: float | None = None
    other_costs_gbp: float | None = None
    confidence_status: str = "explicit"
    is_plated_suspect: bool | None = None
    refiner_id: int | None = None
    staff_notes: str | None = None
    reason: str = "Staff manual verification override"


class DealWorkflowRequest(BaseModel):
    workflow_status: str
    purchased_price_gbp: float | None = None
    staff_notes: str | None = None


class RefinerRuleItem(BaseModel):
    refiner_id: int
    metal: str
    carat: str
    payout_pct: float
    testing_fee_gbp: float = 0.0


class SaveRefinerRulesRequest(BaseModel):
    default_refiner_id: int | None = None
    rules: list[RefinerRuleItem]


class SaveThresholdsRequest(BaseModel):
    min_profit_gbp: float = 50.0
    min_margin_pct: float = 20.0
    default_refiner_payout_pct: float = 96.5
    default_testing_fee_gbp: float = 0.0
    alert_exclude_manual_review: bool = True


class ToggleSourceRequest(BaseModel):
    is_enabled: bool


class UpdateSourceConfigRequest(BaseModel):
    search_terms: list[str] | str | None = None
    rate_limit_rpm: int | None = None
    default_buyer_premium_pct: float | None = None
    default_tax_pct: float | None = None
    permission_status: str | None = None
    compliance_notes: str | None = None


class PollRequest(BaseModel):
    source_id: int | None = None
    use_async_celery: bool = True


class ImportFeedRequest(BaseModel):
    source_id: int
    format: str = "csv"
    content: str


class PlaywrightScrapeRequest(BaseModel):
    source_id: int | None = None
    target_url: str | None = None
    run_demo_catalog: bool = False


class CreateUserRequest(BaseModel):
    name: str = Field(min_length=2)
    email: WorkEmail
    password: str = Field(min_length=8)
    role: str = "staff"
    allowed_ips: str | None = None


class UpdateUserRequest(BaseModel):
    role: str | None = None
    is_active: bool | None = None
    allowed_ips: str | None = None
    new_password: str | None = None
    reset_mfa: bool = False


class IntegrationsSaveRequest(BaseModel):
    data: dict[str, Any] = {}
