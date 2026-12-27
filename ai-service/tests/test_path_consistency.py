"""PC-2: what follows from three steps at a time, and which entries it follows from."""

import itertools
from typing import Any

from hypothesis import given
from hypothesis import strategies as st

from matabe_ai.temporal.allen import ALL, compose, inverse, mask_of, names_of, relation_between
from matabe_ai.temporal.entries import ClockTime, Entry, MinimumLength, Relation
from matabe_ai.temporal.path_consistency import check_paths
from schedules import PASSES_PATHS_BUT_IMPOSSIBLE, is_possible, network, steps_of

BEFORE = mask_of(["before", "meets"])


def test_a_conflict_through_a_third_step_names_all_three_entries() -> None:
    fasting_test_infusion: list[Entry] = [
        Relation(1, 1, 2, BEFORE),
        Relation(2, 2, 3, BEFORE),
        Relation(3, 3, 1, BEFORE),
        # Has nothing to do with it
        Relation(4, 3, 4, mask_of(["during"])),
        ClockTime(4, "starts_at", 600),
    ]

    paths = check_paths([1, 2, 3, 4], fasting_test_infusion)

    assert paths.conflict == frozenset(fasting_test_infusion[:3])
    (reason,) = paths.reasons
    assert {reason.first, reason.via, reason.second} == {1, 2, 3}
    assert reason.allowed == 0


def test_the_reasons_come_in_the_order_in_which_they_follow() -> None:
    # 1 before 2 before 3 before 4 before 1
    circle: list[Entry] = [Relation(number, number, number % 4 + 1, BEFORE) for number in range(1, 5)]

    paths = check_paths([1, 2, 3, 4], circle)

    assert paths.conflict == frozenset(circle)
    *steps_between, last = paths.reasons
    assert last.allowed == 0
    assert steps_between
    assert all(reason.allowed for reason in steps_between)
    assert all(reason.via not in (reason.first, reason.second) for reason in paths.reasons)


def test_two_entries_about_the_same_steps_contradict_each_other_directly() -> None:
    entries: list[Entry] = [Relation(1, 1, 2, BEFORE), Relation(2, 2, 1, BEFORE)]

    paths = check_paths([1, 2], entries)

    assert (paths.conflict, paths.reasons) == (frozenset(entries), [])


def test_clock_times_say_something_about_the_order() -> None:
    late_test: list[Entry] = [
        ClockTime(1, "starts_at", 3),
        ClockTime(2, "starts_at", 5),
        ClockTime(2, "ends_at", 7),
        Relation(1, 2, 1, BEFORE),
    ]

    paths = check_paths([1, 2], late_test)

    assert paths.conflict is not None
    assert Relation(1, 2, 1, BEFORE) in paths.conflict
    assert not is_possible([entry for entry in late_test if entry in paths.conflict], range(12))


def test_one_known_end_leaves_the_right_relations() -> None:
    paths = check_paths([1, 2], [ClockTime(1, "ends_at", 60), ClockTime(2, "starts_at", 60)])

    assert names_of(paths.allowed[1, 2]) == ["meets"]


def test_lengths_are_not_part_of_this_algebra() -> None:
    paths = check_paths([1], [ClockTime(1, "starts_at", 0), ClockTime(1, "ends_at", 60), MinimumLength(1, 480)])

    assert paths.conflict is None


def test_this_impossible_network_passes() -> None:
    """The reason why there is a search for a real schedule after it. See test_schedule_search.py."""
    entries = network(PASSES_PATHS_BUT_IMPOSSIBLE)

    assert check_paths([1, 2, 3, 4, 5], entries).conflict is None


@st.composite
def possible_networks(draw: st.DrawFn) -> tuple[list[tuple[int, int]], list[Entry]]:
    """Real spans first, then entries that are true for them."""
    span = st.tuples(st.integers(0, 12), st.integers(1, 6)).map(lambda pair: (pair[0], pair[0] + pair[1]))
    spans = draw(st.lists(span, min_size=2, max_size=6))
    entries: list[Entry] = []
    for first, second in itertools.combinations(range(1, len(spans) + 1), 2):
        if draw(st.booleans()):
            true = relation_between(spans[first - 1], spans[second - 1])
            entries.append(Relation(len(entries) + 1, first, second, true | draw(st.integers(0, ALL))))
    for step, (start, end) in enumerate(spans, start=1):
        if draw(st.booleans()):
            entries.append(ClockTime(step, "starts_at", start))
        if draw(st.booleans()):
            entries.append(ClockTime(step, "ends_at", end))
    return spans, entries


@given(possible_networks())
def test_a_possible_schedule_is_never_refused(case: tuple[list[tuple[int, int]], list[Entry]]) -> None:
    spans, entries = case

    paths = check_paths(range(1, len(spans) + 1), entries)

    assert paths.conflict is None
    for (first, second), allowed in paths.allowed.items():
        assert relation_between(spans[first - 1], spans[second - 1]) & allowed


@st.composite
def random_networks(draw: st.DrawFn, most: int) -> list[Entry]:
    steps = draw(st.integers(2, most))
    pairs = list(itertools.combinations(range(1, steps + 1), 2))
    allowed = st.lists(st.integers(0, 12), min_size=1, max_size=4).map(lambda bits: sum({1 << bit for bit in bits}))
    chosen = draw(st.lists(st.sampled_from(pairs), min_size=1, max_size=8))
    return [Relation(number, *pair, draw(allowed)) for number, pair in enumerate(chosen, start=1)]


@given(random_networks(most=4))
def test_the_named_entries_are_enough_for_the_conflict(entries: list[Entry]) -> None:
    paths = check_paths(steps_of(entries), entries)

    if paths.conflict is None:
        return
    named = [entry for entry in entries if entry in paths.conflict]
    assert not is_possible(named, range(8))
    assert check_paths(steps_of(named), named).conflict is not None


@given(random_networks(most=5), st.randoms(use_true_random=False))
def test_the_order_of_the_entries_changes_nothing(entries: list[Entry], random: Any) -> None:
    mixed = random.sample(entries, len(entries))
    steps = steps_of(entries)

    one, other = check_paths(steps, entries), check_paths(steps, mixed)

    assert (one.conflict is None) == (other.conflict is None)
    if one.conflict is None:
        assert one.allowed == other.allowed


@given(possible_networks())
def test_nothing_more_follows_from_three_steps_at_the_end(case: tuple[list[tuple[int, int]], list[Entry]]) -> None:
    """This is what "path-consistent" means. One round is not enough, because every result can change another one."""
    schedule, entries = case

    allowed = check_paths(range(1, len(schedule) + 1), entries).allowed

    both_ways = allowed | {(second, first): inverse(mask) for (first, second), mask in allowed.items()}
    for one, via, other in itertools.permutations(range(1, len(schedule) + 1), 3):
        assert both_ways[one, other] & ~compose(both_ways[one, via], both_ways[via, other]) == 0


def test_a_change_reaches_steps_that_were_compared_before() -> None:
    # The steps 1 and 2 are compared first, and only the last entry decides about them
    chain: list[Entry] = [Relation(number, number, number + 1, BEFORE) for number in (3, 4, 5)]
    chain += [Relation(1, 1, 3, BEFORE), Relation(2, 6, 2, BEFORE)]

    assert names_of(check_paths(range(1, 7), chain).allowed[1, 2]) == ["before"]
