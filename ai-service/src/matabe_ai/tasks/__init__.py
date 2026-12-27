"""All tasks of the sidecar."""

from typing import Any

from matabe_ai.tasks.base import Task
from matabe_ai.tasks.connection_test import CONNECTION_TEST
from matabe_ai.tasks.medication_safety import MEDICATION_SAFETY

TASKS: list[Task[Any, Any]] = [CONNECTION_TEST, MEDICATION_SAFETY]
