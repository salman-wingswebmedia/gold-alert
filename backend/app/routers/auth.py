from __future__ import annotations

import json
from datetime import datetime, timedelta, timezone
from fastapi import APIRouter, Depends, HTTPException, Request, Response, status
from sqlalchemy.orm import Session

from app.config import get_settings
from app.database import get_db
from app.models import User
from app.schemas import ChangePasswordRequest, LoginRequest, MfaConfirmRequest, MfaDisableRequest, MfaVerifyRequest
from app.security import (
    client_ip_from_request,
    create_access_token,
    decode_token,
    decrypt_secret,
    encrypt_secret,
    generate_recovery_codes,
    generate_totp_secret,
    get_current_user,
    hash_password,
    is_ip_allowed,
    log_audit,
    render_qr_svg,
    totp_uri,
    verify_password,
    verify_totp,
)

router = APIRouter(prefix="/api/auth", tags=["auth"])
settings = get_settings()


def _set_auth_cookie(response: Response, token: str) -> None:
    response.set_cookie(
        key="gold2cash_token",
        value=token,
        httponly=True,
        samesite="lax",
        secure=False,
        max_age=settings.jwt_expire_minutes * 60,
        path="/",
    )


@router.post("/login")
def login(payload: LoginRequest, request: Request, response: Response, db: Session = Depends(get_db)):
    email = payload.email.strip().lower()
    ip = client_ip_from_request(request)
    user = db.query(User).filter(User.email == email).first()

    if not user:
        log_audit(db, "login_failed", "user", None, {"email": email, "reason": "unknown_email"}, request=request)
        raise HTTPException(status_code=401, detail="Invalid email or password.")

    if not user.is_active:
        log_audit(db, "login_blocked", "user", user.id, {"reason": "disabled"}, user=user, request=request)
        raise HTTPException(status_code=403, detail="Account is disabled. Contact an administrator.")

    if user.locked_until and user.locked_until > datetime.now(timezone.utc):
        raise HTTPException(status_code=429, detail="Account temporarily locked due to repeated failed attempts.")

    if not is_ip_allowed(ip, user.allowed_ips):
        log_audit(db, "login_ip_blocked", "user", user.id, {"ip": ip}, user=user, request=request)
        raise HTTPException(status_code=403, detail=f"Access denied from IP address {ip}.")

    if not verify_password(payload.password, user.password_hash):
        user.failed_login_attempts += 1
        if user.failed_login_attempts >= 5:
            user.locked_until = datetime.now(timezone.utc) + timedelta(minutes=15)
        db.commit()
        log_audit(db, "login_failed", "user", user.id, {"attempts": user.failed_login_attempts}, user=user, request=request)
        raise HTTPException(status_code=401, detail="Invalid email or password.")

    user.failed_login_attempts = 0
    user.locked_until = None
    db.commit()

    if user.mfa_enabled and user.mfa_secret_enc:
        mfa_token = create_access_token(user, purpose="mfa_challenge", expire_minutes=5)
        return {"ok": True, "mfa_required": True, "mfa_token": mfa_token, "email": user.email}

    token = create_access_token(user, purpose="access")
    _set_auth_cookie(response, token)
    user.last_login_at = datetime.now(timezone.utc)
    user.last_login_ip = ip
    db.commit()
    log_audit(db, "login_success", "user", user.id, {"mfa": False}, user=user, request=request)
    return {"ok": True, "mfa_required": False, "access_token": token}


@router.post("/mfa")
def verify_mfa_login(payload: MfaVerifyRequest, request: Request, response: Response, db: Session = Depends(get_db)):
    decoded = decode_token(payload.mfa_token)
    if decoded.get("purpose") != "mfa_challenge":
        raise HTTPException(status_code=401, detail="Invalid MFA challenge token.")
    user = db.get(User, int(decoded["sub"]))
    if not user or not user.is_active:
        raise HTTPException(status_code=401, detail="User not active.")

    secret = decrypt_secret(user.mfa_secret_enc)
    code_clean = payload.code.strip().upper()

    if verify_totp(secret, code_clean):
        token = create_access_token(user, purpose="access")
        _set_auth_cookie(response, token)
        user.last_login_at = datetime.now(timezone.utc)
        user.last_login_ip = client_ip_from_request(request)
        db.commit()
        log_audit(db, "login_mfa_success", "user", user.id, {"method": "totp"}, user=user, request=request)
        return {"ok": True, "access_token": token}

    # Check backup recovery codes
    hashes = json.loads(user.mfa_recovery_codes_hash or "[]")
    for idx, h in enumerate(hashes):
        if verify_password(code_clean, h):
            del hashes[idx]
            user.mfa_recovery_codes_hash = json.dumps(hashes)
            token = create_access_token(user, purpose="access")
            _set_auth_cookie(response, token)
            user.last_login_at = datetime.now(timezone.utc)
            user.last_login_ip = client_ip_from_request(request)
            db.commit()
            log_audit(db, "login_mfa_recovery", "user", user.id, {"remaining_codes": len(hashes)}, user=user, request=request)
            return {"ok": True, "used_recovery_code": True, "access_token": token}

    log_audit(db, "login_mfa_failed", "user", user.id, user=user, request=request)
    raise HTTPException(status_code=401, detail="Invalid authenticator or recovery code.")


@router.post("/logout")
def logout(request: Request, response: Response, db: Session = Depends(get_db)):
    response.delete_cookie("gold2cash_token", path="/")
    response.delete_cookie("wingmedia_token", path="/")
    response.delete_cookie("aurum_token", path="/")
    return {"ok": True}


@router.get("/me")
def me(request: Request, user: User = Depends(get_current_user)):
    return {
        "ok": True,
        "user": {
            "id": user.id,
            "name": user.name,
            "email": user.email,
            "role": user.role,
            "mfa_enabled": user.mfa_enabled,
            "allowed_ips": user.allowed_ips,
            "last_login_at": user.last_login_at.isoformat() if user.last_login_at else None,
            "last_login_ip": user.last_login_ip,
        },
        "client_ip": client_ip_from_request(request),
    }


@router.post("/mfa/setup")
def setup_mfa(user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    secret = generate_totp_secret()
    # Store temporary pending secret encrypted until confirmed
    user.mfa_secret_enc = encrypt_secret(secret)
    if not user.mfa_enabled:
        db.commit()
    uri = totp_uri("YourGold2Cash", user.email, secret)
    svg = render_qr_svg(uri)
    return {"ok": True, "secret": secret, "provisioning_uri": uri, "qr_svg": svg}


@router.post("/mfa/confirm")
def confirm_mfa(payload: MfaConfirmRequest, request: Request, response: Response, user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    secret = decrypt_secret(user.mfa_secret_enc)
    if not secret:
        raise HTTPException(status_code=400, detail="Generate an authenticator QR code first.")
    if not verify_totp(secret, payload.code):
        raise HTTPException(status_code=422, detail="Invalid 6-digit authenticator code.")

    plain_codes, hashed_codes = generate_recovery_codes(8)
    user.mfa_enabled = True
    user.mfa_recovery_codes_hash = json.dumps(hashed_codes)
    user.token_version += 1
    db.commit()

    new_token = create_access_token(user, purpose="access")
    _set_auth_cookie(response, new_token)
    log_audit(db, "mfa_enabled", "user", user.id, user=user, request=request)
    return {"ok": True, "recovery_codes": plain_codes}


@router.post("/mfa/disable")
def disable_mfa(payload: MfaDisableRequest, request: Request, response: Response, user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    if not verify_password(payload.password, user.password_hash):
        raise HTTPException(status_code=403, detail="Current password is incorrect.")
    user.mfa_enabled = False
    user.mfa_secret_enc = None
    user.mfa_recovery_codes_hash = None
    user.token_version += 1
    db.commit()

    _set_auth_cookie(response, create_access_token(user, purpose="access"))
    log_audit(db, "mfa_disabled", "user", user.id, user=user, request=request)
    return {"ok": True}


@router.post("/password")
def change_password(payload: ChangePasswordRequest, request: Request, response: Response, user: User = Depends(get_current_user), db: Session = Depends(get_db)):
    if not verify_password(payload.current_password, user.password_hash):
        raise HTTPException(status_code=403, detail="Current password is incorrect.")
    user.password_hash = hash_password(payload.new_password)
    user.token_version += 1
    db.commit()

    _set_auth_cookie(response, create_access_token(user, purpose="access"))
    log_audit(db, "password_changed", "user", user.id, user=user, request=request)
    return {"ok": True}
