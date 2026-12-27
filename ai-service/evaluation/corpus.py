"""The texts of the invented guidelines.

The drugs do not exist and the numbers have no meaning. Some guidelines contradict each other on purpose (2019 and 2025,
adults and children), because the later checks have to notice it."""

from dataclasses import dataclass
from typing import Literal

LABEL = "Synthetic, not medical guidance / Synthetisch, keine medizinische Leitlinie"
INVENTED_DRUGS = ("Quelvatrin", "Tarpimone", "Nebrulan")


@dataclass(frozen=True)
class Heading:
    text: str


@dataclass(frozen=True)
class Text:
    text: str


@dataclass(frozen=True)
class Items:
    texts: tuple[str, ...]


@dataclass(frozen=True)
class Table:
    # The first row has the names of the columns
    rows: tuple[tuple[str, ...], ...]


@dataclass(frozen=True)
class NextPage:
    pass


@dataclass(frozen=True)
class Guideline:
    file_name: str
    title: str
    drug: str
    language: Literal["de", "en"]
    year: int
    population: Literal["adult", "child"] | None
    parts: tuple[Heading | Text | Items | Table | NextPage, ...]


GUIDELINES = [
    Guideline(
        "quelvatrin_2019_de.pdf",
        "Beispielleitlinie Quelvatrin 2019",
        "Quelvatrin",
        "de",
        2019,
        None,
        (
            Heading("1 Dosierung"),
            Text(
                "Erwachsene sollen Quelvatrin mit einer Startdosis von 10 mg täglich erhalten. Die Tageshöchstdosis "
                "für Erwachsene beträgt 40 mg."
            ),
            Table(
                (
                    ("Gruppe", "Startdosis", "Höchstdosis pro Tag"),
                    ("Erwachsene", "10 mg", "40 mg"),
                    ("Erwachsene über 65 Jahre", "5 mg", "20 mg"),
                )
            ),
            Heading("2 Kontrollen"),
            Text("Der Blutdruck sollte nach vier Wochen gemessen werden."),
            NextPage(),
            Heading("3 Gegenanzeigen"),
            Text("Quelvatrin darf bei schwerer Leberinsuffizienz nicht gegeben werden."),
            Heading("4 Hintergrund"),
            Text("Quelvatrin ist ein erfundener Wirkstoff. Er wurde für dieses Beispiel ausgedacht."),
        ),
    ),
    Guideline(
        "quelvatrin_2025_de.pdf",
        "Beispielleitlinie Quelvatrin 2025",
        "Quelvatrin",
        "de",
        2025,
        None,
        (
            Heading("1 Dosierung"),
            Text(
                "Erwachsene sollen Quelvatrin mit einer Startdosis von 5 mg täglich erhalten. Die Tageshöchstdosis "
                "für Erwachsene beträgt 20 mg. Die frühere Höchstdosis von 40 mg soll nicht mehr verwendet werden."
            ),
            Heading("1.1 Niereninsuffizienz"),
            Table(
                (
                    ("Filtrationsrate", "Startdosis", "Höchstdosis pro Tag"),
                    ("über 60 ml/min", "5 mg", "20 mg"),
                    ("30 bis 60 ml/min", "2,5 mg", "10 mg"),
                    ("unter 30 ml/min", "nicht anwenden", "nicht anwenden"),
                )
            ),
            Heading("2 Kontrollen"),
            Text(
                "Der Blutdruck soll vor der ersten Gabe und nach zwei Wochen gemessen werden. Bei Leukozyten unter "
                "3 x 10^9/l soll die Behandlung unterbrochen werden."
            ),
            NextPage(),
            Heading("3 Gegenanzeigen"),
            Text("Quelvatrin darf nicht gegeben werden bei:"),
            Items(("schwerer Leberinsuffizienz", "bekannter Überempfindlichkeit gegen Quelvatrin", "Schwangerschaft")),
            Heading("4 Warnzeichen"),
            Text("Bei plötzlicher Sehstörung soll sofort eine Notaufnahme aufgesucht werden."),
        ),
    ),
    Guideline(
        "tarpimone_adults_2024_en.pdf",
        "Example guideline: Tarpimone in adults",
        "Tarpimone",
        "en",
        2024,
        "adult",
        (
            Heading("1 Dose"),
            Text(
                "Adults should receive 200 mg of tarpimone twice daily. The maximum dose for adults is 600 mg per day."
            ),
            Heading("2 Monitoring"),
            Text("Liver tests should be repeated after 4 weeks. Routine blood levels are not recommended."),
            NextPage(),
            Heading("3 Contraindications"),
            Text("Tarpimone is contraindicated in adults with severe heart failure."),
            Heading("4 Red flags"),
            Text("Seek emergency care immediately if there is swelling of the face."),
        ),
    ),
    Guideline(
        "tarpimone_children_2024_en.pdf",
        "Example guideline: Tarpimone in children",
        "Tarpimone",
        "en",
        2024,
        "child",
        (
            Heading("1 Dose"),
            Text(
                "Children should receive 5 mg/kg of tarpimone once daily. The maximum dose for children is 100 mg per "
                "day."
            ),
            Heading("2 Monitoring"),
            Text("Liver tests should be repeated after 2 weeks."),
            NextPage(),
            Heading("3 Contraindications"),
            Text("Tarpimone must not be given to children under 6 years."),
            Heading("4 Red flags"),
            Text("Seek emergency care immediately if a child is unusually sleepy."),
        ),
    ),
    Guideline(
        "nebrulan_erwachsene_2023_de.docx",
        "Beispielleitlinie Nebrulan bei Erwachsenen",
        "Nebrulan",
        "de",
        2023,
        "adult",
        (
            Heading("1 Dosierung"),
            Text("Erwachsene sollen einmal täglich 30 mg Nebrulan erhalten."),
            Table((("Woche", "Dosis"), ("1 bis 2", "15 mg"), ("ab 3", "30 mg"))),
            Heading("2 Gegenanzeigen"),
            Items(("Akute Blutung", "Behandlung mit Quelvatrin in den letzten 14 Tagen")),
        ),
    ),
    Guideline(
        "nebrulan_kinder_2023_de.docx",
        "Beispielleitlinie Nebrulan bei Kindern",
        "Nebrulan",
        "de",
        2023,
        "child",
        (
            Heading("1 Dosierung"),
            Text("Kinder sollen einmal täglich 0,5 mg/kg Nebrulan erhalten. Mehr als 15 mg pro Tag sind zu vermeiden."),
            Heading("2 Gegenanzeigen"),
            Text("Nebrulan darf bei Kindern unter 2 Jahren nicht angewendet werden."),
        ),
    ),
    Guideline(
        "quelvatrin_2025_en.txt",
        "Example guideline: Quelvatrin 2025",
        "Quelvatrin",
        "en",
        2025,
        None,
        (
            Heading("1 Dose"),
            Text("Adults should start with 5 mg of quelvatrin daily. The maximum dose for adults is 20 mg per day."),
            Heading("2 Contraindications"),
            Text("Quelvatrin must not be given to patients with severe liver disease."),
        ),
    ),
]
