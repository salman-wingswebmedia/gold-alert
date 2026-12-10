from __future__ import annotations

import io
import ipaddress
import json
import secrets
from datetime import datetime, timedelta, timezone
from urllib.parse import urlparse

import bcrypt
import jwt
import pyotp
import qrcode
import qrcode.image.svg
from cryptography.fernet import Fernet, InvalidToken
from fastapi import Depends, HTTPException, Request, status
from sqlalchemy.orm import Session

from app.config import get_settings
from app.database import get_db
from app.models import AuditLog, SystemSetting, User

settings = get_settings()
_fernet = Fernet(settings.effective_encryption_key)


def hash_password(password: str) -> str:
    return bcrypt.hashpw(password.encode("utf-8"), bcrypt.gensalt()).decode("utf-8")


def verify_password(password: str, password_hash: str) -> bool:
    try:
        return bcrypt.checkpw(password.encode("utf-8"), password_hash.encode("utf-8"))
    except Exception:
        return False


def encrypt_secret(plaintext: str) -> str:
    if not plaintext:
        return ""
    return "v1:" + _fernet.encrypt(plaintext.encode("utf-8")).decode("utf-8")


def decrypt_secret(encoded: str | None) -> str:
    if not encoded:
        return ""
    if not encoded.startswith("v1:"):
        return encoded
    try:
        return _fernet.decrypt(encoded[3:].encode("utf-8")).decode("utf-8")
    except InvalidToken:
        return ""


def mask_secret(secret: str) -> str:
    n = len(secret)
    if n == 0:
        return ""
    if n <= 6:
        return "•" * n
    return secret[:3] + ("•" * min(12, n - 6)) + secret[-3:]


def sanitize_url(url: str | None) -> str | None:
    if not url or not url.strip():
        return None
    u = url.strip()
    if u.startswith("/"):
        return u
    parsed = urlparse(u)
    if parsed.scheme.lower() in {"http", "https"} and parsed.netloc:
        return u
    return None


def client_ip_from_request(request: Request | None) -> str:
    if request is None or request.client is None:
        return "127.0.0.1"
    return request.client.host or "127.0.0.1"


def is_ip_allowed(client_ip: str, allowed_list: str | None) -> bool:
    if not allowed_list or not allowed_list.strip():
        return True
    entries = [e.strip() for e in allowed_list.split(",") if e.strip()]
    if not entries:
        return True
    norm_ip = "127.0.0.1" if client_ip == "::1" else client_ip
    try:
        ip_obj = ipaddress.ip_address(norm_ip)
    except ValueError:
        return False

    for entry in entries:
        norm_entry = "127.0.0.1" if entry == "::1" else entry
        try:
            if "/" in norm_entry:
                if ip_obj in ipaddress.ip_network(norm_entry, strict=False):
                    return True
            else:
                if ip_obj == ipaddress.ip_address(norm_entry):
                    return True
        except ValueError:
            continue
    return False


def generate_totp_secret() -> str:
    return pyotp.random_base32()


def verify_totp(secret: str, code: str) -> bool:
    clean = "".join(ch for ch in code if ch.isdigit())
    if len(clean) != 6 or not secret:
        return False
    return pyotp.TOTP(secret).verify(clean, valid_window=1)


def totp_uri(issuer: str, email: str, secret: str) -> str:
    return pyotp.TOTP(secret).provisioning_uri(name=email, issuer_name=issuer)


def render_qr_svg(data: str) -> str:
    img = qrcode.make(data, image_factory=qrcode.image.svg.SvgPathImage, box_size=8, border=3)
    buf = io.BytesIO()
    img.save(buf)
    return buf.getvalue().decode("utf-8")


def generate_recovery_codes(count: int = 8) -> tuple[list[str], list[str]]:
    plain: list[str] = []
    hashed: list[str] = []
    for _ in range(count):
        code = f"{secrets.token_hex(2).upper()}-{secrets.token_hex(2).upper()}"
        plain.append(code)
        hashed.append(hash_password(code))
    return plain, hashed


def create_access_token(user: User, purpose: str = "access", expire_minutes: int | None = None) -> str:
    mins = expire_minutes if expire_minutes is not None else settings.jwt_expire_minutes
    now = datetime.now(timezone.utc)
    payload = {
        "sub": str(user.id),
        "email": user.email,
        "role": user.role,
        "ver": user.token_version,
        "purpose": purpose,
        "iat": int(now.timestamp()),
        "exp": int((now + timedelta(minutes=mins)).timestamp()),
    }
    return jwt.encode(payload, settings.effective_jwt_secret, algorithm=settings.jwt_algorithm)


def decode_token(token: str) -> dict:
    try:
        return jwt.decode(token, settings.effective_jwt_secret, algorithms=[settings.jwt_algorithm])
    except jwt.PyJWTError as exc:
        raise HTTPException(status_code=status.HTTP_401_UNAUTHORIZED, detail="Invalid or expired session token.") from exc


def get_current_user(request: Request, db: Session = Depends(get_db)) -> User:
    token = (
        request.cookies.get("gold2cash_token")
        or request.cookies.get("wingmedia_token")
        or request.cookies.get("aurum_token")
    )
    if not token:
        auth_header = request.headers.get("Authorization", "")
        if auth_header.startswith("Bearer "):
            token = auth_header[7:].strip()
    if not token:
        raise HTTPException(status_code=status.HTTP_401_UNAUTHORIZED, detail="Authentication required.")

    payload = decode_token(token)
    if payload.get("purpose") != "access":
        raise HTTPException(status_code=status.HTTP_401_UNAUTHORIZED, detail="MFA verification required.")

    user = db.get(User, int(payload["sub"]))
    if not user or not user.is_active or user.token_version != int(payload.get("ver", -1)):
        raise HTTPException(status_code=status.HTTP_401_UNAUTHORIZED, detail="Session invalidated or account disabled.")

    if not is_ip_allowed(client_ip_from_request(request), user.allowed_ips):
        raise HTTPException(status_code=status.HTTP_403_FORBIDDEN, detail="Access denied from your IP address.")
    return user


def require_admin(user: User = Depends(get_current_user)) -> User:
    if user.role != "admin":
        raise HTTPException(status_code=status.HTTP_403_FORBIDDEN, detail="Administrator privileges required.")
    return user


def get_setting(db: Session, key: str, default=None):
    row = db.get(SystemSetting, key)
    if not row or row.setting_value is None or row.setting_value == "":
        return default
    raw = decrypt_secret(row.setting_value) if row.is_secret else row.setting_value
    if raw == "":
        return default
    if row.value_type == "number":
        try:
            return float(raw)
        except ValueError:
            return default
    if row.value_type == "boolean":
        return raw.lower() in {"1", "true", "yes", "on"}
    if row.value_type == "json":
        try:
            return json.loads(raw)
        except Exception:
            return default
    return raw


def set_setting(
    db: Session,
    key: str,
    value,
    user_id: int | None = None,
    is_secret: bool | None = None,
    value_type: str | None = None,
    description: str | None = None,
) -> None:
    row = db.get(SystemSetting, key)
    sec_flag = is_secret if is_secret is not None else (row.is_secret if row else False)
    v_type = value_type or (row.value_type if row else "string")

    if isinstance(value, bool):
        str_val = "1" if value else "0"
    elif isinstance(value, (dict, list)):
        str_val = json.dumps(value)
    else:
        str_val = "" if value is None else str(value)

    if sec_flag and str_val:
        str_val = encrypt_secret(str_val)

    if row:
        row.setting_value = str_val
        row.is_secret = sec_flag
        row.value_type = v_type
        if description is not None:
            row.description = description
        row.updated_by = user_id
    else:
        row = SystemSetting(
            setting_key=key,
            setting_value=str_val,
            is_secret=sec_flag,
            value_type=v_type,
            description=description,
            updated_by=user_id,
        )
        db.add(row)
    db.commit()


def log_audit(
    db: Session,
    action: str,
    entity_type: str | None = None,
    entity_id: str | int | None = None,
    details: dict | None = None,
    user: User | None = None,
    request: Request | None = None,
) -> None:
    entry = AuditLog(
        user_id=user.id if user else None,
        user_email=user.email if user else None,
        action=action,
        entity_type=entity_type,
        entity_id=str(entity_id) if entity_id is not None else None,
        ip_address=client_ip_from_request(request) if request else "worker",
        user_agent=(request.headers.get("User-Agent", "")[:250] if request else "Celery/System"),
        details_json=json.dumps(details, default=str) if details else None,
    )
    db.add(entry)
    db.commit()
