"""All tasks of the sidecar."""

from typing import Any

from matabe_ai.tasks.base import Task
from matabe_ai.tasks.connection_test import CONNECTION_TEST
from matabe_ai.tasks.guideline_ask import GUIDELINE_ASK
from matabe_ai.tasks.guideline_extract import GUIDELINE_EXTRACT
from matabe_ai.tasks.guideline_index import GUIDELINE_INDEX
from matabe_ai.tasks.medication_safety import MEDICATION_SAFETY
from matabe_ai.tasks.photo_check import PHOTO_CHECK
from matabe_ai.tasks.schedule_check import SCHEDULE_CHECK

TASKS: list[Task[Any, Any]] = [
    CONNECTION_TEST,
    MEDICATION_SAFETY,
    SCHEDULE_CHECK,
    GUIDELINE_EXTRACT,
    GUIDELINE_INDEX,
    GUIDELINE_ASK,
    PHOTO_CHECK,
]
