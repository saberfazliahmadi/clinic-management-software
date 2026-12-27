"""The second layer of the redaction. Laravel removes the known data of the patient first, this one knows only patterns.

contracts/redaction_v1.json holds the examples that both layers have to pass. Names in free text can not be found with
patterns, so this is no promise that a text is anonymous."""

import re
import unicodedata
from collections import Counter
from collections.abc import Callable
from dataclasses import dataclass

_YEAR = r"(?:1[2-9][0-9]{2}|20[0-9]{2})"
_MONTH_SUFFIX = r"(?:[ \u200c]?ماه)?"
_NOT_IN_NUMBER = r"(?<![0-9])(?<![0-9][./\-])"
_DAY = r"(?:3[01]|[12][0-9]|0?[1-9])"
_MONTH = r"(?:1[0-2]|0?[1-9])"
_MONTH_NAME = (
    r"(?:January|February|March|April|May|June|July|August|September|October|November|December"
    r"|Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sept|Sep|Oct|Nov|Dec"
    r"|Januar|Jänner|Februar|März|Maerz|Mrz|Mai|Juni|Juli|Oktober|Okt|Dezember|Dez"
    r"|فروردین|اردیبهشت|خرداد|تیر|مرداد|شهریور|مهر|آبان|آذر|دی|بهمن|اسفند"
    r"|ژانویه|فوریه|مارس|آوریل|مه|می|ژوئن|ژوئیه|جولای|اوت|آگوست|سپتامبر|اکتبر|نوامبر|دسامبر)"
)
# A number with a unit behind it is a dose or a duration and not the end of a phone number
_NO_UNIT = (
    r"(?![0-9])(?! ?(?:%|(?:mg|mcg|[µμ]g|g|kg|ml|mmol|IE|IU|Einheiten|Tabletten?|Tage?|Wochen?|Monate?"
    r"|tablets?|units?|days?|weeks?|months?|hours?|h|x"
    r"|میلی|گرم|واحد|قرص|عدد|روز|هفته|ماه|ساعت|بار)(?![^\W\d_])))"
)
_ORDINAL = r"(?:st|nd|rd|th)?"
_PHONE_LABEL = (
    r"(?:(?:telephone|phone|mobile|cell|fax)(?: (?:number|no))?(?: is)?|(?:telefon|handy|mobil|fax)(?:nummer|nr)?|tel"
    r"|whatsapp|تلفن(?: همراه| ثابت)?|موبایل|شماره تماس|شماره همراه)"
)
_NEXT_DIGITS = rf"(?:[ \-/]{{1,3}}|\.)[0-9]{{2,8}}{_NO_UNIT}"


def _digits(count: int) -> str:
    return rf"(?=(?:[ \-/().]{{0,3}}[0-9]){{{count}}})"


def _with_year(match: re.Match[str]) -> str:
    year = match.groupdict().get("year")
    return f"[DATE:{year}]" if year and len(year) == 4 else "[DATE]"


# The order matters: a date or a bank account would otherwise be taken for a phone number
_PATTERNS: list[tuple[str, str, str | Callable[[re.Match[str]], str]]] = [
    (
        "EMAIL",
        r"""(?<![^\s@<>"',;:()\[\]])[^\s@<>"',;:()\[\]]+@[^\s@<>"',;:()\[\]]+\.[^\s@<>"',;:()\[\]]{2,}""",
        "[EMAIL]",
    ),
    ("URL", r"""(?:https?://|www\.)[^\s<>"'\[\]]+""", "[URL]"),
    ("IBAN", r"(?<![A-Z0-9])[A-Z]{2}[0-9]{2}(?:[ \-]?[0-9]{4}){4,5}(?:[ \-]?[0-9]{1,4})?(?![A-Z0-9])", "[IBAN]"),
    ("DATE", rf"(?<![0-9])(?P<year>{_YEAR})([./\-]){_MONTH}\2{_DAY}(?![0-9])", _with_year),
    ("DATE", rf"{_NOT_IN_NUMBER}{_DAY}([./\-]){_MONTH}\1(?P<year>{_YEAR}|[0-9]{{2}})(?![0-9])", _with_year),
    ("DATE", rf"{_NOT_IN_NUMBER}{_MONTH}/{_DAY}/(?P<year>{_YEAR}|[0-9]{{2}})(?![0-9])", _with_year),
    (
        "DATE",
        rf"(?<![0-9]){_DAY}{_ORDINAL}\.? {{1,3}}(?:of )?{_MONTH_NAME}{_MONTH_SUFFIX}\.?,? {{1,3}}"
        rf"(?P<year>{_YEAR})(?![0-9])",
        _with_year,
    ),
    ("DATE", rf"(?<!\w){_MONTH_NAME}\.? {{1,3}}{_DAY}{_ORDINAL},? {{1,3}}(?P<year>{_YEAR})(?![0-9])", _with_year),
    ("ID", r"(?<![0-9])[0-9]{4}(?:[ \-]?[0-9]{4}){3}(?![0-9])", "[ID]"),
    ("ID", r"(?<![0-9])(?:[0-9]{3}-[0-9]{6}-[0-9]|[0-9]{3}-[0-9]{2}-[0-9]{4})(?![0-9])", "[ID]"),
    ("ID", r"(?<![A-Z0-9])[A-Z][0-9]{9}(?![A-Z0-9])", "[ID]"),
    (
        "PHONE",
        rf"(?<!\w)({_PHONE_LABEL}[.:#]{{0,2}} {{0,3}})"
        rf"{_digits(5)}\+?\(?[0-9]{{2,15}}\)?(?:{_NEXT_DIGITS}){{0,5}}(?![0-9])",
        r"\1[PHONE]",
    ),
    (
        "PHONE",
        rf"(?<![0-9A-Z+])(?:\+{_digits(8)}|00{_digits(10)})[1-9][0-9]{{0,14}}(?: ?\(0\) ?[0-9]{{1,8}})?"
        rf"(?:{_NEXT_DIGITS}){{0,6}}(?![0-9])",
        "[PHONE]",
    ),
    ("PHONE", r"(?<![0-9])0[ \-]?9(?:[ \-]?[0-9]){9}(?![0-9])", "[PHONE]"),
    (
        "PHONE",
        rf"(?<![0-9A-Z.,]){_digits(8)}\(?0[1-9][0-9]{{1,4}}\)?(?:{_NEXT_DIGITS}){{1,4}}(?![0-9])",
        "[PHONE]",
    ),
    ("PHONE", r"(?<![0-9A-Z.,])0[1-9][0-9]{6,12}(?![0-9])", "[PHONE]"),
    (
        "PHONE",
        r"(?<![0-9])(?:\([2-9][0-9]{2}\) ?[0-9]{3}[\-. ]?[0-9]{4}|[2-9][0-9]{2}([\-.])[0-9]{3}\1[0-9]{4})(?![0-9])",
        "[PHONE]",
    ),
    ("ID", r"(?<![0-9])(?<![0-9][.,])[0-9]{10,}(?![0-9])", "[ID]"),
]
_RULES = [(kind, re.compile(pattern, re.IGNORECASE), replacement) for kind, pattern, replacement in _PATTERNS]

_CHARACTERS = (
    {0x06F0 + digit: str(digit) for digit in range(10)}
    | {0x0660 + digit: str(digit) for digit in range(10)}
    # Full-width forms of ASCII
    | {code: chr(code - 0xFEE0) for code in range(0xFF01, 0xFF5F)}
    | {0x064A: "ی", 0x0649: "ی", 0x0643: "ک"}
    | dict.fromkeys([0x00A0, *range(0x2000, 0x200B), 0x202F, 0x205F, 0x3000], " ")
    | dict.fromkeys([0x2010, 0x2011, 0x2012, 0x2013, 0x2212], "-")
    # Control and invisible signs (not tab and line break), the long line of Arabic letters and the signs for vowels
    | dict.fromkeys(
        [
            *(code for code in [*range(0x20), 0x7F] if chr(code) not in "\t\n\r"),
            *(0x00AD, 0x0640, 0x200B, 0x200E, 0x200F, 0xFEFF),
            *range(0x064B, 0x0653),
            *range(0x202A, 0x202F),
            *range(0x2060, 0x206A),
        ]
    )
)


@dataclass(frozen=True)
class Redaction:
    text: str
    counts: dict[str, int]


def normalize(text: str) -> str:
    """One way to write every digit and letter. NFC and not NFKC, which would turn 10² into 102."""
    normalized = unicodedata.normalize("NFC", text).translate(_CHARACTERS)
    return re.sub(r"(?<=[0-9])[\u200c\u200d]+(?=[0-9])", "", normalized)


def redact(text: str) -> Redaction:
    counts: Counter[str] = Counter()
    text = normalize(text)
    for kind, pattern, replacement in _RULES:
        text, count = pattern.subn(replacement, text)
        if count:
            counts[kind] += count
    return Redaction(text, dict(counts))
