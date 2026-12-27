"""The search for a real schedule, and the smallest set of entries when there is none."""

import itertools

import pytest
from hypothesis import given
from hypothesis import settings as hypothesis_settings
from hypothesis import strategies as st

from matabe_ai.reasoning.findings import VerificationError
from matabe_ai.temporal import search
from matabe_ai.temporal.allen import ALL, mask_of
from matabe_ai.temporal.conflicts import can_be_shorter, shrink
from matabe_ai.temporal.entries import ClockTime, Entry, MinimumLength, Relation
from matabe_ai.temporal.path_consistency import check_paths
from matabe_ai.temporal.search import Budget, BudgetUsedUpError, find_schedule, fits
from schedules import PASSES_PATHS_BUT_IMPOSSIBLE, is_possible, network, steps_of

BEFORE = mask_of(["before", "meets"])
APART = mask_of(["before", "meets", "met_by", "after"])


def find(entries: list[Entry], units: int = 100_000) -> dict[int, tuple[int, int]] | None:
    return find_schedule(steps_of(entries), entries, Budget(units))


def test_a_schedule_keeps_every_entry() -> None:
    entries: list[Entry] = [
        ClockTime(1, "starts_at", 600),
        ClockTime(2, "starts_at", -120),
        MinimumLength(2, 480),
        Relation(1, 2, 3, mask_of(["meets"])),
        Relation(2, 3, 1, BEFORE),
        Relation(3, 4, 1, mask_of(["during"])),
    ]

    schedule = find(entries)

    assert schedule is not None
    assert (schedule[1][0], schedule[2][0]) == (600, -120)
    assert schedule[2][1] - schedule[2][0] >= 480
    assert schedule[2][1] == schedule[3][0]
    assert schedule[3][1] <= 600
    assert schedule[1][0] < schedule[4][0] < schedule[4][1] < schedule[1][1]


def test_steps_without_a_length_get_an_example_that_looks_like_one() -> None:
    schedule = find([ClockTime(1, "starts_at", 600), Relation(1, 1, 2, BEFORE), Relation(2, 3, 1, BEFORE)])

    assert schedule == {1: (600, 615), 2: (615, 630), 3: (585, 600)}


def test_the_example_length_never_makes_a_schedule_impossible() -> None:
    schedule = find([ClockTime(1, "starts_at", 600), ClockTime(2, "starts_at", 605), Relation(1, 1, 2, BEFORE)])

    assert schedule == {1: (600, 601), 2: (605, 620)}


def test_a_step_without_any_connection_gets_a_place_too() -> None:
    assert find_schedule([1, 2], [ClockTime(1, "starts_at", 600)], Budget(100)) == {1: (600, 615), 2: (600, 615)}


@pytest.mark.parametrize(
    "entries",
    [
        [ClockTime(1, "starts_at", 600), ClockTime(1, "ends_at", 540)],
        [ClockTime(1, "starts_at", 600), ClockTime(1, "ends_at", 600)],
        [ClockTime(1, "starts_at", 0), ClockTime(1, "ends_at", 420), MinimumLength(1, 480)],
        [
            ClockTime(1, "starts_at", -120),
            MinimumLength(1, 480),
            Relation(1, 1, 2, BEFORE),
            ClockTime(2, "starts_at", 300),
        ],
        [Relation(1, 1, 2, BEFORE), Relation(2, 2, 1, BEFORE)],
    ],
)
def test_entries_that_do_not_fit_have_no_schedule(entries: list[Entry]) -> None:
    assert find(entries) is None
    assert set(shrink(entries, entries, Budget(100_000)).entries) == set(entries)


def test_three_long_steps_do_not_fit_into_a_short_day() -> None:
    """Only the lengths make this impossible, no two steps are the problem."""
    day: list[Entry] = [ClockTime(4, "starts_at", 480), ClockTime(4, "ends_at", 480 + 170)]
    within = [Relation(number, number, 4, mask_of(["during", "starts", "finishes"])) for number in (1, 2, 3)]
    apart = [
        Relation(number, first, second, APART)
        for number, (first, second) in enumerate(itertools.combinations((1, 2, 3), 2), start=4)
    ]
    entries = [*day, *within, *apart, *(MinimumLength(step, 60) for step in (1, 2, 3))]

    assert check_paths(steps_of(entries), entries).conflict is None
    assert find(entries) is None
    entries[1] = ClockTime(4, "ends_at", 480 + 180)
    assert find(entries) is not None


def test_the_network_that_passes_the_paths_has_no_schedule() -> None:
    entries: list[Entry] = [*network(PASSES_PATHS_BUT_IMPOSSIBLE)]

    assert check_paths(steps_of(entries), entries).conflict is None
    assert find(entries) is None
    # Five spans have ten ends
    assert not is_possible(entries, range(10))

    conflict = shrink(entries, entries, Budget(1_000_000))
    assert conflict.is_minimal
    assert find(conflict.entries) is None
    for left_out in conflict.entries:
        assert find([entry for entry in conflict.entries if entry != left_out]) is not None


entries_of_small_networks = st.lists(
    st.one_of(
        st.builds(
            Relation,
            st.integers(1, 1_000),
            st.just(1),
            st.sampled_from([2, 3]),
            st.integers(1, ALL),
        ),
        st.builds(Relation, st.integers(1, 1_000), st.just(3), st.just(2), st.integers(1, ALL)),
        st.builds(ClockTime, st.integers(1, 3), st.sampled_from(["starts_at", "ends_at"]), st.integers(8, 11)),
        st.builds(MinimumLength, st.integers(1, 3), st.integers(1, 4)),
    ),
    min_size=1,
    max_size=8,
    unique=True,
)


@hypothesis_settings(max_examples=300)
@given(entries_of_small_networks)
def test_the_search_agrees_with_trying_every_time(entries: list[Entry]) -> None:
    schedule = find(entries)

    # Clock times from 8 to 11, and enough room before and after them for steps without a time
    assert (schedule is not None) == is_possible(entries, range(20))
    if schedule is not None:
        assert fits(schedule, entries)


@hypothesis_settings(max_examples=300)
@given(entries_of_small_networks)
def test_no_entry_of_a_conflict_can_be_left_out(entries: list[Entry]) -> None:
    if find(entries) is not None:
        return

    conflict = shrink(entries, entries, Budget(1_000_000))

    assert conflict.is_minimal
    assert set(conflict.entries) <= set(entries)
    assert not is_possible(conflict.entries, range(20))
    for left_out in conflict.entries:
        assert is_possible([entry for entry in conflict.entries if entry != left_out], range(20))


@given(entries_of_small_networks)
def test_a_conflict_of_the_paths_is_always_a_conflict_of_the_search(entries: list[Entry]) -> None:
    if check_paths(steps_of(entries), entries).conflict is not None:
        assert find(entries) is None


@pytest.mark.parametrize(
    ("entries", "expected"),
    [
        ([ClockTime(1, "starts_at", -120), ClockTime(1, "ends_at", 360)], False),
        ([ClockTime(1, "starts_at", -120), ClockTime(1, "ends_at", 359)], True),
        ([ClockTime(1, "starts_at", -120)], True),
        # Until the next step, whose time is known
        (
            [ClockTime(1, "starts_at", -120), Relation(1, 1, 2, mask_of(["meets"])), ClockTime(2, "starts_at", 400)],
            False,
        ),
        ([ClockTime(1, "starts_at", -120), Relation(1, 1, 2, BEFORE), ClockTime(2, "starts_at", 400)], True),
    ],
)
def test_only_clock_times_show_that_a_step_is_long_enough(entries: list[Entry], expected: bool) -> None:
    length = MinimumLength(1, 480)

    assert can_be_shorter(length, [*entries, length], Budget(1_000)) is expected


def test_the_search_stops_when_its_budget_is_used_up() -> None:
    # Nine steps of an hour, one after the other in any order, in eight hours
    steps = range(1, 10)
    crowded: list[Entry] = [
        ClockTime(10, "starts_at", 0),
        ClockTime(10, "ends_at", 480),
        *(MinimumLength(step, 60) for step in steps),
        *(Relation(step, step, 10, mask_of(["during", "starts", "finishes"])) for step in steps),
        *(Relation(10 + n, *pair, APART) for n, pair in enumerate(itertools.combinations(steps, 2))),
    ]
    with pytest.raises(BudgetUsedUpError):
        find(crowded, units=500)

    conflict = shrink(crowded[:4], crowded[:4], Budget(0))
    assert (conflict.entries, conflict.is_minimal) == (crowded[:4], False)


def test_a_schedule_that_does_not_fit_is_never_given(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(search, "_place", lambda *_: {1: (600, 610), 2: (605, 620)})

    with pytest.raises(VerificationError):
        find([ClockTime(1, "starts_at", 600), Relation(1, 1, 2, BEFORE)])


@pytest.mark.parametrize(
    ("schedule", "is_right"),
    [
        ({1: (600, 660), 2: (660, 700)}, True),
        ({1: (601, 660), 2: (660, 700)}, False),
        ({1: (600, 661), 2: (660, 700)}, False),
        ({1: (600, 659), 2: (660, 700)}, False),
        ({1: (600, 660), 2: (660, 660)}, False),
        ({1: (600, 660)}, False),
    ],
)
def test_the_last_check_reads_the_times_only(schedule: dict[int, tuple[int, int]], is_right: bool) -> None:
    entries: list[Entry] = [ClockTime(1, "starts_at", 600), MinimumLength(1, 60), Relation(1, 1, 2, BEFORE)]

    assert fits(schedule, entries) is is_right
