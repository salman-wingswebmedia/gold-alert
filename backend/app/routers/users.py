from __future__ import annotations

from fastapi import APIRouter, Depends, HTTPException, Request
from sqlalchemy.orm import Session

from app.database import get_db
from app.models import AuditLog, User
from app.schemas import CreateUserRequest, UpdateUserRequest
from app.security import hash_password, log_audit, require_admin

router = APIRouter(prefix="/api/users", tags=["users"])


@router.get("")
def users_index(admin: User = Depends(require_admin), db: Session = Depends(get_db)):
    users = db.query(User).order_by(User.id.asc()).all()
    logs = db.query(AuditLog).order_by(AuditLog.created_at.desc()).limit(80).all()
    return {
        "ok": True,
        "users": [
            {
                "id": u.id,
                "name": u.name,
                "email": u.email,
                "role": u.role,
                "mfa_enabled": u.mfa_enabled,
                "allowed_ips": u.allowed_ips,
                "is_active": u.is_active,
                "last_login_at": u.last_login_at.isoformat() if u.last_login_at else None,
                "last_login_ip": u.last_login_ip,
                "created_at": u.created_at.isoformat(),
            }
            for u in users
        ],
        "audit_logs": [
            {
                "id": l.id,
                "user_email": l.user_email,
                "action": l.action,
                "entity_type": l.entity_type,
                "entity_id": l.entity_id,
                "ip_address": l.ip_address,
                "details_json": l.details_json,
                "created_at": l.created_at.isoformat(),
            }
            for l in logs
        ],
    }


@router.post("", status_code=201)
def create_user(payload: CreateUserRequest, request: Request, admin: User = Depends(require_admin), db: Session = Depends(get_db)):
    email = payload.email.strip().lower()
    if db.query(User).filter(User.email == email).first():
        raise HTTPException(status_code=409, detail="A user with this email already exists.")
    role = payload.role if payload.role in ("admin", "staff") else "staff"
    u = User(
        name=payload.name.strip(),
        email=email,
        password_hash=hash_password(payload.password),
        role=role,
        allowed_ips=(payload.allowed_ips or "").strip() or None,
        is_active=True,
    )
    db.add(u)
    db.commit()
    db.refresh(u)
    log_audit(db, "user_created", "user", u.id, {"email": email, "role": role}, user=admin, request=request)
    return {"ok": True, "id": u.id}


@router.post("/{user_id}")
def update_user(user_id: int, payload: UpdateUserRequest, request: Request, admin: User = Depends(require_admin), db: Session = Depends(get_db)):
    target = db.get(User, user_id)
    if not target:
        raise HTTPException(status_code=404, detail="User not found.")

    new_role = payload.role if payload.role in ("admin", "staff") else target.role
    new_active = payload.is_active if payload.is_active is not None else target.is_active
    if target.id == admin.id and (not new_active or new_role != "admin"):
        raise HTTPException(status_code=400, detail="Cannot demote or disable your own Admin account.")

    bump = False
    if payload.reset_mfa:
        target.mfa_enabled = False
        target.mfa_secret_enc = None
        target.mfa_recovery_codes_hash = None
        bump = True
    if payload.new_password:
        if len(payload.new_password) < 8:
            raise HTTPException(status_code=422, detail="Password must be at least 8 characters.")
        target.password_hash = hash_password(payload.new_password)
        bump = True
    if not new_active or new_role != target.role:
        bump = True

    target.role = new_role
    target.is_active = new_active
    if payload.allowed_ips is not None:
        target.allowed_ips = payload.allowed_ips.strip() or None
    if bump:
        target.token_version += 1

    db.commit()
    log_audit(db, "user_updated", "user", target.id, {"role": new_role, "is_active": new_active, "reset_mfa": payload.reset_mfa}, user=admin, request=request)
    return {"ok": True}
