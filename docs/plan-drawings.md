# Najenga: drawings that come alive

Homeowners see their build through Najenga. This plan turns a project from a
pile of records into a house the client can follow, room by room: what is done,
what was checked, what it cost, and where the problems are. Each phase builds
on the one before it.

## Where the idea came from

Claude Code can drive Blender to turn a floor plan into a rendered, furnished
3D walkthrough. That is a hands-on pipeline (a desktop, Blender, a graphics
card) run for one plan at a time. It does not run inside Najenga every time a
client uploads a drawing. Najenga gets two things from it:

- **A service OKJTech offers**: a 3D render or walkthrough made for a client's
  project and uploaded to Najenga as photos or documents. No code needed.
- **A lighter version inside Najenga**: the plan is read once into rooms
  (shapes, names, sizes), and the browser draws them and keeps them current
  from the project's real records. That is phases 2 and 3.

## Phase 1: zones, milestones and checkpoints

The ground everything else stands on. No AI.

| Step | What | Status |
|---|---|---|
| 1.1 | **Zones**: a project's parts (Kitchen, Living room, Garden), each with an optional budget. `project_zones`; a nullable `zone_id` on milestones (`project_timelines`), expenses, photos and documents. A record keeps its zone only while it stays in the zone's project. | Done (#107) |
| 1.2 | **Zones page** (`/zones`): the switcher's project, one card per zone: spent against its budget, milestones done, checkpoints signed off, photos. Add, rename, re-budget and delete zones. **Zone page** (`/zones/{zone}`): that zone's milestones, latest photos and expenses. | Done (#107) |
| 1.3 | **Zone on the forms**: milestone, expense, photo and document forms (create, upload and edit) get a Zone field listing the chosen project's zones. Hidden while the project has none. | Done (#107) |
| 1.4 | **Checkpoints** on a milestone (`milestone_checkpoints`): what must be true before it counts as done ("Waste pipe 450 mm from the corner"). Editors add them and mark them done, with a photo of the project as evidence where the checkpoint asks for one. The project's client signs each one off. Shown on the milestone's page. | Done (#107) |
| 1.5 | **Progress**: a milestone's progress is its checkpoints signed off out of all of them. Shown on the timeline, the zone cards and the project's Overview. | Done (#107) |
| 1.6 | Zone on to-dos (`tasks.zone_id`), and a zone's open to-dos on its page. | Done (#108) |
| 1.7 | **Stage payments**: an amount on a milestone. The project's client releases it once every checkpoint is signed off; it becomes an expense (approved) in the milestone's project and zone, and the amount can't change after. | Done (#108) |

**Who does what.** Owners and editors manage zones, milestones and
checkpoints. Viewers read. Only the project's client (`projects.client_id`, the
homeowner) signs a checkpoint off; signing off a checkpoint that needs a photo
waits for the photo.

## Phase 2: the plan becomes the project's map

| Step | What | Status |
|---|---|---|
| 2.1 | **Floor plans** (`floor_plans`): a plan from a PDF (its first page, drawn in the browser with pdf.js) or a photo of a paper plan, kept as an image. Several per project (one per floor). | Done (#109) |
| 2.1a | **A file already uploaded**: a plan (and an expense's receipt) can be a photo or document already in the project, picked from its files and used in place, not copied (`floor_plans.photo_id`, `expenses.receipt_media_id`). A PDF still has its first page drawn. A document the project already has (same contents) isn't uploaded again. | This PR |
| 2.2 | **Rooms**: shapes on the plan (x and y from 0 to 1 across the image), each with a name, an optional area and a zone. **Claude reads them** (`FloorPlanReader`: one call per read, Claude Opus 5.5 with structured output, run after the response; the page follows it). People correct them in the editor: pick a room, drag its corners or the whole room (arrow keys move a corner), add and remove rooms. On save, a room without a zone can get a new zone of its own name. Without an API key, rooms are drawn by hand. | Done (#109) |
| 2.3 | **Progress map**: the plan with each room coloured by its zone's checkpoints signed off, on the Zones page (one tab per floor) and on a zone's page (its room picked out). A room opens its zone. | Done (#109) |
| 2.4 | **Pins** (`plan_pins`): click the plan to pin an issue, a photo of the project or a note at that spot. A pin falls in the room under it and takes that room's zone; an issue opens a to-do there (source `plan`), and resolving the pin ticks the to-do off. Pins are listed by room on the plan page; open ones show on the progress maps, and a zone's page lists its pins. Owners and editors pin; members see them. Also: a whole room moves with the arrow keys. | Done (#110) |
| 2.5 | **Pins without a mouse**: in Pins mode the plan takes focus; the arrow keys move a marker (Shift for bigger steps), the room under it is announced, and Enter opens the pin dialog there. | This PR |

Needs: `ANTHROPIC_API_KEY` on the server for Claude to read plans (`config/services.php` → `anthropic`). Each read is one request with the plan image.

## Phase 3: the house in 3D, in the browser

| Step | What | Status |
|---|---|---|
| 3.1 | **The plan in 3D** (`/floor-plans/{plan}/3d`, three.js, loaded with that page only): the plan on the ground, each room's walls standing on its outline, and pins above them. Drag to turn, scroll or pinch to zoom, click a room to pick it. The plan's size in metres comes from the rooms with an area (the middle answer), else 15 m across. | Done (#111) |
| 3.2 | **Time slider**: from the project's start to its end (or today, whichever is later), with Play. On each day a room's walls rise with its zone's checkpoints signed off by then (else its milestones completed by their end date), coloured as on the 2D map; pins appear on the day they were made. The side panel lists each zone's progress on that day. | Done (#111) |
| 3.3 | **Floors**: each plan is on a floor (`floor_plans.level`, ground floor unless set). The 3D view can show all of the project's floors, one above the other. **Doors and windows** (`floor_plans.openings`): points on a wall with a kind and a width; Claude reads them with the rooms, and people add, move (arrow keys), change and remove them in the plan's Doors & windows mode. In 3D a door leaves a gap with a lintel, a window a sill and a lintel. | This PR |

Not photoreal. It updates itself from the records every day.

## Phase 4: help from Claude, and the premium service

| Step | What | Status |
|---|---|---|
| 4.1 | **Measured against drawn**: a checkpoint can carry the drawn measurement and a tolerance (10 mm unless set). Marking it done asks for what was measured; outside the tolerance it is flagged, and the client signs it off only by accepting it as built. | Done (#112) |
| 4.2 | **Photo check**: Claude looks at a checkpoint's photo against what the checkpoint asks (and its measurement) and says it looks right, raises a doubt, or can't tell, in a sentence or two for the homeowner. Run on request, after the response; shown beside the photo. A person still signs off. A new photo or measurement clears it. | Done (#112) |
| 4.3 | **Weekly report** (`/reports`, `weekly_reports`): the week's facts per zone, worked out from the records (spending, photos, checkpoints done and signed off, measurements outside tolerance, milestones finished and next week, issues pinned, resolved and open); Claude writes them up for the homeowner, adding nothing the facts don't say (after the response; without a key the report is the facts). Sent to everyone on the project: in the app, by email, and on WhatsApp to those who wrote to the business in the last 24 hours. A WhatsApp template for reports (to reach people outside that window) needs approving in Meta first. | Done (#112) |
| 4.4 | **Weekly reports, further**: with `META_WHATSAPP_REPORT_TEMPLATE` set to an approved template (`{{1}}` the project and week, `{{2}}` the summary, `{{3}}` the link), reports reach people on WhatsApp outside the 24-hour window. An owner can have last week's report written and sent each Monday morning (`reports:send-weekly`, scheduled). Reports print cleanly. | This PR |

- **Blender walkthroughs** stay a service OKJTech sells.
- Not planned: catching a wall 5 cm out from phone photos. That needs a laser
  or LiDAR scan.

## Kit candidates

- A project's parts (zones) with a budget and progress, and checkpoints with
  evidence and sign-off, are not particular to construction. Once Najenga's
  have settled, they can move to `okjt/laravel-kit` and `@okjt/dashboard`.
- Phase 2's plan viewer with pins is the same.

## Checks for every step

- `php artisan test`, `npm run test:js`, `npm run build`.
- The dashboard screenshots (`npm run test:visual`) unchanged, or each
  difference named in the PR; desktop and 390 px screenshots of new pages.
