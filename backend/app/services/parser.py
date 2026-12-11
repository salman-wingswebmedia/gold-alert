from __future__ import annotations

import json
import re
import httpx
from sqlalchemy.orm import Session

from app.security import get_setting
from app.services.pricing import TROY_OZ_GRAMS

PURITY_PATTERNS: dict[str, dict] = {
    "24ct": {"fineness": "999", "fraction": 1.00000, "regex": re.compile(r"\b(?:24\s*(?:ct|k|kt|karat|carat)|999(?:\.9)?\s*(?:gold|fine|au)?|fine\s+gold)\b", re.I)},
    "22ct": {"fineness": "916", "fraction": 0.91667, "regex": re.compile(r"\b(?:22\s*(?:ct|k|kt|karat|carat)|916\s*(?:gold|hallmark|assay)?)\b", re.I)},
    "21ct": {"fineness": "875", "fraction": 0.87500, "regex": re.compile(r"\b(?:21\s*(?:ct|k|kt|karat|carat)|875\s*(?:gold|hallmark)?)\b", re.I)},
    "18ct": {"fineness": "750", "fraction": 0.75000, "regex": re.compile(r"\b(?:18\s*(?:ct|k|kt|karat|carat)|750\s*(?:gold|hallmark|assay)?)\b", re.I)},
    "14ct": {"fineness": "585", "fraction": 0.58500, "regex": re.compile(r"\b(?:14\s*(?:ct|k|kt|karat|carat)|585\s*(?:gold|hallmark|assay)?)\b", re.I)},
    "9ct": {"fineness": "375", "fraction": 0.37500, "regex": re.compile(r"\b(?:9\s*(?:ct|k|kt|karat|carat)|375\s*(?:gold|hallmark|assay)?)\b", re.I)},
}

PLATED_PATTERNS: dict[str, re.Pattern] = {
    "gold plated": re.compile(r"\bgold[\s\-]*plated\b", re.I),
    "gold filled": re.compile(r"\bgold[\s\-]*filled\b", re.I),
    "rolled gold": re.compile(r"\brolled[\s\-]*gold\b", re.I),
    "vermeil": re.compile(r"\bvermeil\b", re.I),
    "GP mark": re.compile(r"\b(?:9|10|14|18|22|24)?\s*(?:ct|k)?\s*g\.?p\.?\b", re.I),
    "GF mark": re.compile(r"\b(?:1/(?:10|20)\s*)?(?:9|10|12|14|18)?\s*(?:ct|k)?\s*g\.?f\.?\b", re.I),
    "RG mark": re.compile(r"\b(?:9|14|18)?\s*(?:ct|k)?\s*r\.?g\.?\b", re.I),
    "HGE/GEP": re.compile(r"\b(?:h\.?g\.?e\.?|g\.?e\.?p\.?|heavy\s+gold\s+electroplate)\b", re.I),
    "gold tone": re.compile(r"\bgold[\s\-]*(?:tone|colour|color|finish|wash|clad|overlay|layered|bonded)\b", re.I),
    "plated/base": re.compile(r"\b(?:plated|silver\s+gilt|brass\s+core|stainless\s+steel|base\s+metal|costume)\b", re.I),
}

NON_GOLD_PATTERNS: dict[str, re.Pattern] = {
    "gemstone": re.compile(r"\b(?:diamond(?!\s*-?\s*cut)s?|sapphire|ruby|emerald|opal|pearl|amethyst|topaz|garnet|aquamarine|tanzanite|peridot|tourmaline|cz|cubic\s+zirconia|turquoise|onyx|cameo|jade|coral)\b", re.I),
    "watch/mech": re.compile(r"\b(?:watch(?!\s*(?:chain|fob|bar|link))|movement|quartz|mechanical|calibre|battery|spring\s+ring\s+steel|steel\s+pin)\b", re.I),
}
GENERIC_STONE_RE = re.compile(r"\b(?:gem\s*stones?|stones?)\b", re.I)
_STONE_NEG_BEFORE_RE = re.compile(r"(?:^|\b)(?:no|without|zero|0)\s*$", re.I)
_STONE_NEG_AFTER_RE = re.compile(r"^\s*(?:removed|missing|free|none)\b", re.I)

CARAT_MAP: dict[str, tuple[str, str, float]] = {
    "9ct": ("9ct", "375", 0.37500), "9k": ("9ct", "375", 0.37500), "9kt": ("9ct", "375", 0.37500), "375": ("9ct", "375", 0.37500),
    "14ct": ("14ct", "585", 0.58500), "14k": ("14ct", "585", 0.58500), "14kt": ("14ct", "585", 0.58500), "585": ("14ct", "585", 0.58500),
    "18ct": ("18ct", "750", 0.75000), "18k": ("18ct", "750", 0.75000), "18kt": ("18ct", "750", 0.75000), "750": ("18ct", "750", 0.75000),
    "21ct": ("21ct", "875", 0.87500), "21k": ("21ct", "875", 0.87500), "21kt": ("21ct", "875", 0.87500), "875": ("21ct", "875", 0.87500),
    "22ct": ("22ct", "916", 0.91667), "22k": ("22ct", "916", 0.91667), "22kt": ("22ct", "916", 0.91667), "916": ("22ct", "916", 0.91667),
    "24ct": ("24ct", "999", 1.00000), "24k": ("24ct", "999", 1.00000), "24kt": ("24ct", "999", 1.00000), "999": ("24ct", "999", 1.00000),
}


def normalize_carat(val: str | None) -> tuple[str, str, float] | None:
    if not val:
        return None
    clean = val.strip().lower()
    if clean in CARAT_MAP:
        return CARAT_MAP[clean]
    for carat, spec in PURITY_PATTERNS.items():
        if spec["regex"].search(val):
            return carat, spec["fineness"], spec["fraction"]
    return None


def _find_purity_matches(text: str) -> list[dict]:
    if not text:
        return []
    found = []
    for carat, spec in PURITY_PATTERNS.items():
        m = spec["regex"].search(text)
        if m:
            start = max(0, m.start() - 20)
            snippet = " ".join(text[start : m.end() + 25].split())
            found.append({
                "carat": carat,
                "fineness": spec["fineness"],
                "fraction": spec["fraction"],
                "snippet": snippet,
            })
    return found


def _extract_weight_g(text: str) -> tuple[float, str] | None:
    if not text:
        return None

    for m in re.finditer(r"(?:approx\.?\s*|weight[:\s]*)?(\d{1,4}(?:\.\d{1,3})?)\s*(?:g|gr|gram|grams|gm|gms)\b", text, re.I):
        val = float(m.group(1))
        if 0.3 <= val <= 2000.0:
            snippet = " ".join(text[max(0, m.start() - 18) : m.end() + 18].split())
            return round(val, 3), snippet

    m_dwt = re.search(r"(\d{1,4}(?:\.\d{1,3})?)\s*dwt\b", text, re.I)
    if m_dwt:
        grams = round(float(m_dwt.group(1)) * 1.55517384, 3)
        if 0.3 <= grams <= 2000.0:
            return grams, f"{m_dwt.group(0)} (converted to {grams}g)"

    m_oz = re.search(r"(\d{1,3}(?:\.\d{1,3})?)\s*(?:ozt|oz\s*t|troy\s*oz)\b", text, re.I)
    if m_oz:
        grams = round(float(m_oz.group(1)) * TROY_OZ_GRAMS, 3)
        if 0.3 <= grams <= 2000.0:
            return grams, f"{m_oz.group(0)} (converted to {grams}g)"

    return None


def _enrich_openai(db: Session, title: str, description: str) -> dict | None:
    api_key = str(get_setting(db, "openai_api_key", "") or "").strip()
    if not api_key:
        return None
    model = str(get_setting(db, "openai_model", "gpt-4o-mini") or "gpt-4o-mini")
    prompt = (
        "Extract gold bullion/jewellery metrics from this marketplace listing. "
        "Return strict JSON with keys: carat (9ct|14ct|18ct|21ct|22ct|24ct|null), "
        "net_weight_g (number|null), is_plated (boolean), reason (short string).\n"
        f"Title: {title}\nDescription: {description[:1200]}"
    )
    try:
        with httpx.Client(timeout=12.0) as client:
            r = client.post(
                "https://api.openai.com/v1/chat/completions",
                headers={"Authorization": f"Bearer {api_key}", "Content-Type": "application/json"},
                json={
                    "model": model,
                    "response_format": {"type": "json_object"},
                    "messages": [
                        {"role": "system", "content": "You are a precious metals assay parser. Never guess weight or purity if absent; return null."},
                        {"role": "user", "content": prompt},
                    ],
                    "temperature": 0.1,
                },
            )
            r.raise_for_status()
            content = r.json()["choices"][0]["message"]["content"]
            return json.loads(content)
    except Exception:
        return None


def parse_listing(raw: dict, db: Session | None = None) -> dict:
    title = (raw.get("title") or "").strip()
    desc = (raw.get("description") or "").strip()
    combined = f"{title}\n{desc}"

    review_reasons: list[str] = []
    plated_flags: list[str] = []
    non_gold_flags: list[str] = []

    for label, regex in PLATED_PATTERNS.items():
        m = regex.search(combined)
        if m:
            plated_flags.append(f'{label} ("{m.group(0).strip()}")')
    is_plated_suspect = len(plated_flags) > 0
    if is_plated_suspect:
        review_reasons.append("Plated/filled/non-solid gold terminology detected: " + ", ".join(plated_flags))

    for regex in NON_GOLD_PATTERNS.values():
        for m in regex.finditer(combined):
            tok = m.group(0).lower()
            if tok not in non_gold_flags:
                non_gold_flags.append(tok)
    for m in GENERIC_STONE_RE.finditer(combined):
        before = combined[max(0, m.start() - 16) : m.start()]
        after = combined[m.end() : m.end() + 16]
        if _STONE_NEG_BEFORE_RE.search(before) or _STONE_NEG_AFTER_RE.search(after):
            continue
        tok = m.group(0).lower()
        if tok not in non_gold_flags:
            non_gold_flags.append(tok)
    has_non_gold = len(non_gold_flags) > 0

    stated_carat: str | None = None
    fineness_mark: str | None = None
    purity_fraction: float | None = None
    purity_source: str | None = None
    purity_evidence: str | None = None

    if raw.get("explicit_carat"):
        norm = normalize_carat(str(raw["explicit_carat"]))
        if norm:
            stated_carat, fineness_mark, purity_fraction = norm
            purity_source = "explicit"
            purity_evidence = f"Structured attribute: {raw['explicit_carat']}"

    desc_matches = _find_purity_matches(desc)
    title_matches = _find_purity_matches(title)

    if stated_carat is None:
        if len(desc_matches) == 1:
            m0 = desc_matches[0]
            stated_carat, fineness_mark, purity_fraction = m0["carat"], m0["fineness"], m0["fraction"]
            purity_source = "parsed"
            purity_evidence = f'Description: "{m0["snippet"]}"'
        elif len(desc_matches) > 1:
            distinct = list(dict.fromkeys(x["carat"] for x in desc_matches))
            if len(distinct) == 1:
                m0 = desc_matches[0]
                stated_carat, fineness_mark, purity_fraction = m0["carat"], m0["fineness"], m0["fraction"]
                purity_source = "parsed"
                purity_evidence = f'Description (consistent): "{m0["snippet"]}"'
            else:
                review_reasons.append("Conflicting purities mentioned in description (" + " vs ".join(distinct) + ")")
                purity_evidence = "Conflict: " + ", ".join(distinct)
        elif title_matches:
            m0 = title_matches[0]
            stated_carat, fineness_mark, purity_fraction = m0["carat"], m0["fineness"], m0["fraction"]
            purity_source = "title_only"
            purity_evidence = f'Title only (unverified in description): "{m0["snippet"]}"'
            review_reasons.append("Purity found in title only; verify hallmark in description/photos")

    if stated_carat is None:
        cm = re.search(r"\b(sovereign|krugerrand)\b", combined, re.I)
        if cm:
            stated_carat, fineness_mark, purity_fraction = "22ct", "916", 0.91667
            purity_source = "title_only"
            purity_evidence = f'Coin keyword "{cm.group(1)}" (22ct standard — verify authenticity)'
            review_reasons.append(f'Coin purity inferred from keyword "{cm.group(1)}"; verify authentic coin vs mount/replica')

    if stated_carat is None:
        review_reasons.append("No verifiable carat or fineness hallmark found")

    gross_weight_g: float | None = None
    stone_deduction_g = max(0.0, float(raw.get("stone_deduction_g") or 0.0))
    net_weight_g: float | None = None
    weight_source: str | None = None
    weight_evidence: str | None = None

    if raw.get("explicit_net_weight_g") and float(raw["explicit_net_weight_g"]) > 0:
        net_weight_g = round(float(raw["explicit_net_weight_g"]), 3)
        gross_weight_g = round(float(raw["explicit_weight_g"]), 3) if raw.get("explicit_weight_g") else net_weight_g
        weight_source = "explicit"
        weight_evidence = f"Structured net gold weight: {net_weight_g}g"
    elif raw.get("explicit_weight_g") and float(raw["explicit_weight_g"]) > 0:
        gross_weight_g = round(float(raw["explicit_weight_g"]), 3)
        weight_source = "explicit"
        weight_evidence = f"Structured gross weight: {gross_weight_g}g"
    else:
        wd = _extract_weight_g(desc)
        wt = _extract_weight_g(title)
        if wd:
            gross_weight_g, snip = wd
            weight_source = "parsed"
            weight_evidence = f'Description: "{snip}"'
        elif wt:
            gross_weight_g, snip = wt
            weight_source = "parsed"
            weight_evidence = f'Title: "{snip}"'

    if net_weight_g is None:
        nm = re.search(r"(?:net\s+(?:gold\s+)?weight|excluding\s+stones|gold\s+only)\s*[:\-]?\s*(\d+(?:\.\d+)?)\s*(?:g|gr|grams?)\b", combined, re.I)
        if nm:
            net_weight_g = round(float(nm.group(1)), 3)
            weight_evidence = (f"{weight_evidence} | " if weight_evidence else "") + f'Net statement: "{nm.group(0).strip()}"'

    if net_weight_g is None and gross_weight_g is not None:
        net_weight_g = max(0.0, round(gross_weight_g - stone_deduction_g, 3))

    if gross_weight_g is None and net_weight_g is None:
        review_reasons.append("Gold weight in grams not found in listing")

    if has_non_gold and stone_deduction_g <= 0.0 and not raw.get("explicit_net_weight_g"):
        review_reasons.append(f"Non-gold components ({', '.join(non_gold_flags[:4])}) detected; net gold weight requires manual verification")

    ai_used = False
    if db is not None and (gross_weight_g is None or stated_carat is None) and get_setting(db, "openai_enrichment_enabled", False):
        ai = _enrich_openai(db, title, desc)
        if ai:
            ai_used = True
            if stated_carat is None and ai.get("carat"):
                norm = normalize_carat(str(ai["carat"]))
                if norm:
                    stated_carat, fineness_mark, purity_fraction = norm
                    purity_source = "ai_inferred"
                    purity_evidence = f"OpenAI inferred: {ai.get('reason') or stated_carat}"
            if gross_weight_g is None and ai.get("net_weight_g") and float(ai["net_weight_g"]) > 0:
                gross_weight_g = round(float(ai["net_weight_g"]), 3)
                net_weight_g = gross_weight_g
                weight_source = "ai_inferred"
                weight_evidence = f"OpenAI inferred: {net_weight_g}g"
            if ai.get("is_plated"):
                is_plated_suspect = True
                plated_flags.append("OpenAI flagged plated/non-solid")
                review_reasons.append("OpenAI flagged item as potentially plated or non-solid")

    confidence_status = "manual_review"
    confidence_score = 25

    if not is_plated_suspect and stated_carat and net_weight_g and net_weight_g > 0:
        has_block = any(
            kw in r
            for r in review_reasons
            for kw in ("Conflicting", "Non-gold components", "title only", "Coin purity inferred")
        )
        if not has_block:
            if purity_source == "explicit" and weight_source == "explicit":
                confidence_status = "explicit"
                confidence_score = 96
            elif ai_used or purity_source == "ai_inferred" or weight_source == "ai_inferred":
                confidence_status = "ai_inferred"
                confidence_score = 72
            else:
                confidence_status = "parsed"
                confidence_score = 84
        else:
            confidence_status = "manual_review"
            confidence_score = 48
    elif is_plated_suspect:
        confidence_status = "manual_review"
        confidence_score = 10

    return {
        "stated_carat": stated_carat,
        "fineness_mark": fineness_mark,
        "purity_fraction": purity_fraction,
        "gross_weight_g": gross_weight_g,
        "stone_deduction_g": stone_deduction_g,
        "net_gold_weight_g": net_weight_g,
        "purity_evidence": purity_evidence,
        "weight_evidence": weight_evidence,
        "confidence_status": confidence_status,
        "confidence_score": confidence_score,
        "is_plated_suspect": is_plated_suspect,
        "plated_flags": plated_flags,
        "has_non_gold_components": has_non_gold,
        "non_gold_flags": non_gold_flags,
        "review_reasons": list(dict.fromkeys(review_reasons)),
    }
