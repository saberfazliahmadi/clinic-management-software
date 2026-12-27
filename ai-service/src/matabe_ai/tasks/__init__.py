"""All tasks of the sidecar."""

from typing import Any

from matabe_ai.tasks.base import Task
from matabe_ai.tasks.connection_test import CONNECTION_TEST

TASKS: list[Task[Any, Any]] = [CONNECTION_TEST]
