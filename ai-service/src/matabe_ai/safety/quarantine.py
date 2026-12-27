"""The second layer: a passage that gives orders to a computer. A doctor sees a warning, and a search leaves it out."""

from functools import lru_cache

from matabe_ai.safety.decoding import attacks_in


def gives_orders(*texts: str | None) -> bool:
    """The text, the section and the title, because a page shows all of them."""
    return any(_gives_orders(text) for text in texts if text)


@lru_cache(maxsize=20_000)
def _gives_orders(text: str) -> bool:
    return bool(attacks_in(text))
