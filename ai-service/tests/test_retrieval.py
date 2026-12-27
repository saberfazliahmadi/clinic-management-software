"""The parts of the search: words, compounds, concepts, the ranked lists and what brings them together."""

from typing import Any

import pytest

from matabe_ai.retrieval.bm25 import Bm25
from matabe_ai.retrieval.concepts import concepts_in
from matabe_ai.retrieval.decompound import Decompounder
from matabe_ai.retrieval.fingerprints import sha256_of_entry, version_of
from matabe_ai.retrieval.fusion import reciprocal_rank_fusion
from matabe_ai.retrieval.index import MAX_PASSAGES, ClinicIndex, IndexEntry, IndexStore
from matabe_ai.retrieval.normalize import stems_of, words_of
from matabe_ai.retrieval.rerank import TRUST_BOOST, FeatureReranker, Scored, boost_trusted
from matabe_ai.retrieval.vectors import SparseVectors
from matabe_ai.retrieval.vocabulary import CONCEPTS

DECOMPOUNDER = Decompounder()


def make_entry(number: int, text: str, **changes: Any) -> IndexEntry:
    values: dict[str, Any] = {
        "id": number,
        "text": text,
        "section": None,
        "title": "Beispielleitlinie",
        "year": 2025,
        "language": "de",
        "kind": "recommendation",
        "population": "unclear",
        "guideline_population": "all",
        "trust_level": 1,
    } | changes
    return IndexEntry(sha256=sha256_of_entry(**{k: v for k, v in values.items() if k != "id"}), **values)


def index_of(*entries: IndexEntry) -> ClinicIndex:
    return ClinicIndex(entries, version_of((entry.id, entry.sha256) for entry in entries))


def words(text: str) -> list[str]:
    return [word.text for word in words_of(text)]


# Words


def test_words_have_their_place_in_the_question_and_leave_out_the_little_ones() -> None:
    assert [(word.text, word.start, word.end) for word in words_of("Wie hoch ist die Dosis?")] == [
        ("hoch", 4, 8),
        ("dosis", 17, 22),
    ]


def test_numbers_keep_their_comma_and_both_ways_to_write_it_are_the_same() -> None:
    assert words("0,5 mg/kg") == words("0.5 mg/kg") == ["0.5", "mg", "kg"]


def test_what_the_redaction_left_behind_is_no_word() -> None:
    assert words("[DATE:2025] Blutdruck [PHONE] [NAME]") == ["blutdruck"]


@pytest.mark.parametrize(
    ("one", "other"),
    [
        ("Höchstdosis", "Hoechstdosis"),
        ("Niere", "Nieren"),
        ("Kontrolle", "Kontrollen"),
        ("tablet", "tablets"),
        ("große", "grosse"),
        ("a\u0308rztlich", "ärztlich"),
    ],
)
def test_forms_of_one_word_share_a_stem(one: str, other: str) -> None:
    assert set(stems_of(words(one)[0])) & set(stems_of(words(other)[0]))


# Compounds


@pytest.mark.parametrize(
    ("compound", "parts"),
    [
        ("tageshöchstdosis", ["tag", "höchst", "dosis"]),
        ("nierenfunktionsstörung", ["niere", "funktion", "störung"]),
        ("leberinsuffizienz", ["leber", "insuffizienz"]),
        ("dosisanpassung", ["dosis", "anpassung"]),
        ("gewichtskontrolle", ["gewicht", "kontrolle"]),
        ("schilddrüsenerkrankung", ["schilddrüse", "erkrankung"]),
    ],
)
def test_a_german_compound_is_cut_at_its_linking_letters(compound: str, parts: list[str]) -> None:
    assert DECOMPOUNDER.split(compound) == tuple(stems_of(part)[0] for part in parts)


@pytest.mark.parametrize("word", ["quelvatrin", "dosis", "monitoring", "contraindicated", "erwachsene", "patienten"])
def test_a_word_that_is_no_compound_stays_whole(word: str) -> None:
    assert DECOMPOUNDER.split(word) == ()


def test_the_words_of_the_clinic_are_parts_too() -> None:
    assert Decompounder(["lumetrazin"]).split("lumetrazindosis") == ("lumetrazin", stems_of("dosis")[0])
    assert DECOMPOUNDER.split("lumetrazindosis") == ()


def test_a_very_long_word_costs_no_time() -> None:
    assert DECOMPOUNDER.split("nieren" * 300) == ()


# Concepts


def concepts_of(text: str) -> set[str]:
    return concepts_in(words_of(text), DECOMPOUNDER)


@pytest.mark.parametrize(
    ("german", "english", "concept"),
    [
        ("Nierenfunktionsstörung", "renal impairment", "kidney"),
        ("Leberinsuffizienz", "severe liver disease", "liver"),
        ("Schwangerschaft", "pregnant women", "pregnancy"),
        ("Tageshöchstdosis", "maximum dose", "maximum"),
        ("Gegenanzeigen", "contraindications", "not_allowed"),
        ("Blutverdünner", "blood thinners", "anticoagulant"),
        ("Stillzeit", "breastfeeding", "breastfeeding"),
    ],
)
def test_both_languages_lead_to_the_same_concept(german: str, english: str, concept: str) -> None:
    assert concept in concepts_of(german)
    assert concept in concepts_of(english)


def test_the_concepts_have_no_code_twice_and_no_term_in_two_concepts_of_a_language() -> None:
    codes = [concept.code for concept in CONCEPTS]
    assert len(codes) == len(set(codes))
    for language in ("de", "en"):
        terms = [term for concept in CONCEPTS for term in getattr(concept, language)]
        assert sorted(terms) == sorted(set(terms))
        assert all(getattr(concept, language) for concept in CONCEPTS)


# Ranked lists


def test_bm25_prefers_the_rare_word_and_the_short_text() -> None:
    bm25 = Bm25([{"dose": 1.0, "liver": 1.0}, {"dose": 1.0}, {"dose": 1.0, "a": 1.0, "b": 1.0, "c": 1.0}])

    assert [place for place, _ in bm25.search([{"liver": 1.0}, {"dose": 1.0}])] == [0, 1, 2]
    assert bm25.search([{"unknown": 1.0}]) == []


def test_other_ways_to_say_one_word_of_the_question_count_once() -> None:
    bm25 = Bm25([{"nier": 1.0, "niere": 1.0}, {"nier": 1.0}])

    scores = dict(bm25.search([{"nier": 1.0}]))
    assert dict(bm25.search([{"nier": 1.0, "nieren": 1.0}])) == scores


def test_vectors_find_a_spelling_mistake_and_a_word_of_the_other_language() -> None:
    vectors = SparseVectors([(["quelvatrin"], {"liver"}), (["harvopine"], {"kidney"})])

    assert vectors.search(["quelvartin"], set())[0][0] == 0
    assert vectors.search(["niere"], {"kidney"})[0][0] == 1
    assert vectors.search(["harvopine"], {"kidney"})[0][1] == pytest.approx(1)
    assert vectors.search([], set()) == []


def test_fusion_rewards_a_place_in_both_lists() -> None:
    fused = reciprocal_rank_fusion([[1, 2, 3], [4, 2, 5]])

    assert fused[0][0] == 2
    assert fused[0][1] == pytest.approx(2 / 62)
    # The same score: the smaller number first, so that every run gives the same order
    assert [place for place, _ in fused[1:3]] == [1, 4]


# Trust


def scored(place: int, score: float) -> Scored:
    return Scored(place, score, {})


def test_a_second_confirmation_is_only_a_small_step() -> None:
    near, far = [scored(0, 0.50), scored(1, 0.49)], [scored(0, 0.60), scored(1, 0.50)]

    assert [passage.place for passage in boost_trusted(near, {1})] == [1, 0]
    assert [passage.place for passage in boost_trusted(far, {1})] == [0, 1]
    assert max(passage.score for passage in boost_trusted([scored(0, 1.0)], {0})) == 1
    assert TRUST_BOOST <= 0.03


def test_a_second_confirmation_never_removes_another_passage() -> None:
    # Six passages that say the same with another number. Only five are shown, and the last one has two confirmations
    entries = [
        make_entry(number, f"Die Höchstdosis von Quelvatrin beträgt {number}0 mg.", trust_level=1 + (number == 6))
        for number in range(1, 7)
    ]
    without = [make_entry(number, f"Die Höchstdosis von Quelvatrin beträgt {number}0 mg.") for number in range(1, 7)]

    question = "Höchstdosis Quelvatrin"
    shown = {passage.id for passage in index_of(*entries).search(question).passages}
    assert shown == {passage.id for passage in index_of(*without).search(question).passages}
    assert len(shown) == MAX_PASSAGES


# The whole search

SMALL = index_of(
    make_entry(7, "Quelvatrin darf bei schwerer Leberinsuffizienz nicht gegeben werden.", kind="contraindication"),
    make_entry(8, "The maximum dose for adults is 20 mg per day.", title="Quelvatrin", language="en", kind="dose"),
    make_entry(9, "Der Blutdruck soll nach zwei Wochen gemessen werden.", title="Quelvatrin 2025"),
    make_entry(10, "Children should receive 5 mg/kg of tarpimone.", kind="dose", population="child", language="en"),
)


@pytest.mark.parametrize(
    ("question", "first"),
    [
        ("Quelvatrin Leberfunktionsstörung", 7),
        ("Is quelvatrin allowed in liver disease?", 7),
        ("Tageshöchstdosis Quelvatrin", 8),
        ("When is blood pressure measured on quelvatrin?", 9),
        ("Wie viel Tarpimon bekommt ein Kind?", 10),
    ],
)
def test_the_best_passage_is_first_in_both_languages(question: str, first: int) -> None:
    assert SMALL.search(question).passages[0].id == first


def test_every_stage_says_what_it_did() -> None:
    result = SMALL.search("Quelvatrin Leberfunktionsstörung")

    assert result.outcome == "ranked"
    trace = result.retrieval
    assert trace is not None
    assert [stage.name for stage in trace.stages] == ["bm25", "vectors", "fusion", "rerank", "trust"]
    assert "liver" in trace.concepts
    assert (trace.words, trace.compounds, trace.unknown_words) == (2, 1, [])
    for stage in trace.stages:
        assert [hit.rank for hit in stage.hits] == list(range(1, len(stage.hits) + 1))
        scores = [hit.score for hit in stage.hits]
        assert scores == sorted(scores, reverse=True)
        assert stage.duration_ms >= 0
    assert [hit.id for hit in trace.stages[-1].hits] == [passage.id for passage in result.passages]
    assert set(result.passages[0].features) == set(FeatureReranker.weights)
    assert all(0 <= value <= 1 for passage in result.passages for value in passage.features.values())


def test_words_that_no_passage_has_are_named_by_their_place() -> None:
    question = "Quelvatrin mit Borvexolon"
    trace = SMALL.search(question).retrieval

    assert trace is not None
    assert [question[start:end] for start, end in trace.unknown_words] == ["Borvexolon"]


@pytest.mark.parametrize("question", ["Wer gewinnt am Sonntag das Spiel?", "der die das", "???", "zzz"])
def test_a_question_without_a_fitting_passage_gets_none(question: str) -> None:
    result = SMALL.search(question)

    assert (result.outcome, result.passages) == ("nothing_found", [])


def test_the_same_question_always_gets_the_same_answer() -> None:
    def without_times(index: ClinicIndex) -> dict[str, Any]:
        return index.search("Quelvatrin Dosis").model_dump(
            exclude={"retrieval": {"stages": {"__all__": {"duration_ms"}}}}
        )

    assert without_times(SMALL) == without_times(index_of(*SMALL.entries))
    assert without_times(SMALL) == without_times(index_of(*reversed(SMALL.entries)))


class LikesTheLastOne:
    """Stands for a cross-encoder that is added later."""

    name = "test_reranker"
    lowest_score = 0.0

    def rerank(self, question: Any, passages: Any) -> list[Scored]:
        return [Scored(passage.place, passage.place / 10, {"model": 0.5}) for passage in passages]


def test_another_reranker_can_take_the_place_of_the_features() -> None:
    result = ClinicIndex(SMALL.entries, SMALL.version, reranker=LikesTheLastOne()).search("Quelvatrin")

    assert result.retrieval is not None
    assert result.retrieval.reranker == "test_reranker"
    assert result.passages[0].features == {"model": 0.5}
    assert result.passages[0].id > result.passages[-1].id


# The memory of the service


def test_every_clinic_has_only_its_own_index() -> None:
    store = IndexStore()
    store.put(11, SMALL)

    assert store.find(11, SMALL.version) is SMALL
    assert store.find(12, SMALL.version) is None
    assert store.find(11, "0" * 64) is None


def test_a_new_index_replaces_the_old_one_and_the_longest_unused_one_goes_first() -> None:
    other = index_of(make_entry(1, "Another text."))
    store = IndexStore(max_clinics=2)
    store.put(11, SMALL)
    store.put(12, SMALL)
    assert store.find(11, SMALL.version)
    store.put(13, SMALL)

    assert store.find(12, SMALL.version) is None
    store.put(11, other)
    assert store.find(11, SMALL.version) is None
    assert store.find(11, other.version) is other
    assert store.find(13, SMALL.version) is SMALL


def test_the_version_does_not_depend_on_the_order_and_changes_with_every_field() -> None:
    entry = make_entry(1, "Text")
    changes: list[dict[str, Any]] = [
        {"text": "text"},
        {"section": "1"},
        {"title": "x"},
        {"year": 2024},
        {"language": "en"},
        {"kind": "dose"},
        {"population": "adult"},
        {"guideline_population": "adult"},
        {"trust_level": 2},
    ]
    hashes = {entry.sha256} | {make_entry(1, **({"text": "Text"} | change)).sha256 for change in changes}

    assert len(hashes) == 1 + len(changes)
    assert version_of([(1, "a" * 64), (2, "b" * 64)]) == version_of([(2, "b" * 64), (1, "a" * 64)])
    assert version_of([(1, "a" * 64)]) != version_of([(2, "a" * 64)])


def test_the_drug_of_the_question_counts_more_than_a_similar_sentence_about_another_one() -> None:
    index = index_of(
        make_entry(1, "Bei schwerer Leberinsuffizienz wird die Dosis halbiert.", title="Leitlinie Lumetrazin"),
        make_entry(2, "Der Wirkstoff darf bei Leberkrankheiten nicht gegeben werden.", title="Leitlinie Quelvatrin"),
    )

    passages = index.search("Quelvatrin bei schwerer Leberinsuffizienz").passages

    assert passages[0].id == 2
    assert [passage.features["subject"] for passage in passages if passage.id == 1] in ([], [0.0])


def test_a_drug_that_no_passage_names_gets_no_passage_about_another_one() -> None:
    assert SMALL.search("What is the dose of borvexolone?").outcome == "nothing_found"


def test_many_large_clinics_do_not_fill_the_memory() -> None:
    store = IndexStore(max_entries=2 * len(SMALL.entries))
    for clinic_id in (11, 12, 13):
        store.put(clinic_id, SMALL)

    assert [store.find(clinic_id, SMALL.version) is None for clinic_id in (11, 12, 13)] == [True, False, False]
