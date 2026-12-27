"""The 13 relations between two spans of time, compared with real spans."""

import itertools

import pytest
from hypothesis import given
from hypothesis import strategies as st

from conftest import read_contract
from matabe_ai.temporal.allen import ALL, RELATIONS, blocks_of, compose, inverse, mask_of, names_of, relation_between

# Three spans have six ends, so six different moments show every order of them
SPANS = list(itertools.combinations(range(6), 2))
masks = st.integers(min_value=0, max_value=ALL)


def composed_by_trying(first: int, second: int) -> int:
    found = 0
    for a, b, c in itertools.product(SPANS, repeat=3):
        if relation_between(a, b) & first and relation_between(b, c) & second:
            found |= relation_between(a, c)
    return found


def test_every_pair_of_spans_has_exactly_one_relation() -> None:
    relations = {relation_between(a, b) for a, b in itertools.product(SPANS, repeat=2)}

    assert len(relations) == 13
    assert relations == {mask_of([name]) for name in RELATIONS}


def test_the_names_mean_what_the_contract_says() -> None:
    contract = read_contract("schedule_v1.json")

    assert {name: names_of(relation_between(*spans)) for name, spans in contract["relations"].items()} == {
        name: [name] for name in RELATIONS
    }


def test_the_table_of_compositions_is_the_one_from_real_spans() -> None:
    table: dict[tuple[int, int], int] = dict.fromkeys(
        ((mask_of([a]), mask_of([b])) for a, b in itertools.product(RELATIONS, repeat=2)), 0
    )
    for a, b, c in itertools.product(SPANS, repeat=3):
        table[relation_between(a, b), relation_between(b, c)] |= relation_between(a, c)

    assert {pair: compose(*pair) for pair in table} == table
    # The sizes that are known for this table
    sizes = [found.bit_count() for found in table.values()]
    assert {size: sizes.count(size) for size in set(sizes)} == {1: 97, 3: 42, 5: 24, 9: 3, 13: 3}


@given(masks, masks)
def test_a_composition_of_lists_is_the_sum_of_its_parts(first: int, second: int) -> None:
    expected = 0
    for a, b in itertools.product(names_of(first), names_of(second)):
        expected |= compose(mask_of([a]), mask_of([b]))
    assert compose(first, second) == expected


@given(masks, masks)
def test_a_composition_can_be_read_from_the_other_side(first: int, second: int) -> None:
    assert inverse(inverse(first)) == first
    assert inverse(compose(first, second)) == compose(inverse(second), inverse(first))


@pytest.mark.parametrize(("first", "second"), list(itertools.product(SPANS[:9], repeat=2)))
def test_the_inverse_is_the_relation_from_the_other_side(first: tuple[int, int], second: tuple[int, int]) -> None:
    assert inverse(relation_between(first, second)) == relation_between(second, first)


@given(masks)
def test_the_blocks_of_a_list_cover_it_exactly(mask: int) -> None:
    """The search tries one block after the other, so nothing may be missing and nothing may be added."""
    covered = 0
    for block in blocks_of(mask):
        fitting = 0
        for a, b in itertools.product(SPANS, repeat=2):
            points = (*a, *b)
            if all(points[later] - points[earlier] >= gap for earlier, later, gap in block):
                fitting |= relation_between(a, b)
        assert fitting
        assert fitting & ~mask == 0
        covered |= fitting
    assert covered == mask


def test_the_phrases_of_the_form_need_at_most_two_blocks() -> None:
    for phrase, names in read_contract("schedule_v1.json")["phrases"].items():
        assert 1 <= len(blocks_of(mask_of(names))) <= 2, phrase


def test_unknown_names_are_refused() -> None:
    with pytest.raises(ValueError, match="sideways"):
        mask_of(["before", "sideways"])
