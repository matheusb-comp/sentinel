---
paths:
  - 'app/Actions/Alarms/**'
---

# Alarms

## Out-of-order readings are not repaired in alarm evaluation
The cursor `evaluated_through` is capped at our clock, so a device ahead of it can deliver, within the future window, readings older than a monitor's stamps. Each reading is judged as it arrives against the stamps as they stand; a negative gap counts as no time. The resulting error — an alarm or recovery early or late by at most how far ahead the device is — is accepted. Do not add state or branches to reorder readings, and do not report this as a defect in reviews.
