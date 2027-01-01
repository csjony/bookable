<div align="center">

# Bookable

**Room and desk booking for an office in Symfony and PostgreSQL, where the database itself makes double bookings impossible.**

<p><a href="https://csjony.github.io/bookable/app/"><img alt="Open the app" src="https://img.shields.io/badge/App-open%20now-2557d6?style=for-the-badge"></a>
<a href="https://bookable-demo.onrender.com/"><img alt="Live server" src="https://img.shields.io/badge/Live%20server-may%20take%20a%20minute%20to%20wake-1e293b?style=for-the-badge"></a>
<a href="https://csjony.github.io/bookable/"><img alt="Tour" src="https://img.shields.io/badge/Tour-screenshots-475569?style=for-the-badge"></a></p>

<sub>The app link opens at once with data recorded from the real server in CI. The live server saves changes too; it sleeps when idle, so its first visit can take up to a minute.</sub>

<p><a href="https://github.com/csjony/bookable/actions/workflows/ci.yml"><img alt="CI" src="https://github.com/csjony/bookable/actions/workflows/ci.yml/badge.svg"></a>
<a href="https://github.com/csjony/bookable/actions/workflows/pages.yml"><img alt="Demo site build" src="https://github.com/csjony/bookable/actions/workflows/pages.yml/badge.svg"></a><br>
<img alt="PHP 8.4" src="https://img.shields.io/badge/PHP%208.4-777BB4?style=flat-square&logo=php&logoColor=white">
<img alt="Symfony 7.4" src="https://img.shields.io/badge/Symfony%207.4-000000?style=flat-square&logo=symfony&logoColor=white">
<img alt="Doctrine ORM 3" src="https://img.shields.io/badge/Doctrine%20ORM%203-FC6A31?style=flat-square">
<img alt="PostgreSQL" src="https://img.shields.io/badge/PostgreSQL-4169E1?style=flat-square&logo=postgresql&logoColor=white">
<img alt="PHPStan level 8" src="https://img.shields.io/badge/PHPStan%20level%208-4F5B93?style=flat-square">
<img alt="PHPUnit 12" src="https://img.shields.io/badge/PHPUnit%2012-3C9CD7?style=flat-square">
<img alt="license MIT" src="https://img.shields.io/badge/license%20MIT-64748b?style=flat-square"></p>

</div>

> Portfolio project, built with AI-assisted engineering.

![Bookable walkthrough: today's timeline, rooms, desks on the floor plan, find a room, my bookings and insights](docs/walkthrough.gif)

The live app runs on a free server that sleeps when idle, so the first visit can take about a minute; the data is made up and resets when it restarts. The demo site opens instantly: screenshots CI takes of the running app on every push.

## For reviewers

**What it shows, in 30 seconds**

- PostgreSQL exclusion constraints (`EXCLUDE USING gist` over time ranges) that make overlapping bookings impossible, with a test where eight people book the same room at the same moment, sixty times over.
- A booking policy that explains refusals, shared by single and weekly bookings.
- No-show release: rooms nobody checks into within 15 minutes go back to everyone.
- Symfony done properly: attribute routing, validated DTOs, access-token security, PHPStan level 8 and API tests against a real database.

**Code worth reading**

| File | Why |
| --- | --- |
| [`migrations/Version20261221000000.php`](migrations/Version20261221000000.php#L55) | The exclusion constraints that rule out double bookings |
| [`src/Booking/BookingService.php`](src/Booking/BookingService.php) | Booking, weekly series, moves, check-in and no-show release |
| [`src/Booking/BookingPolicy.php`](src/Booking/BookingPolicy.php) | Booking rules that return reasons, not just a no |
| [`tests/Race/SameMomentTest.php`](tests/Race/SameMomentTest.php) | Eight processes racing for the same slots |
| [`src/Insights/Insights.php`](src/Insights/Insights.php) | Usage insights in SQL |
| [`tests/Api/BookingApiTest.php`](tests/Api/BookingApiTest.php) | API tests against PostgreSQL |

## Demo

**[Open the live app](https://bookable-demo.onrender.com/)**: runs on a free server that sleeps when idle, so the first visit can take about a minute. The data is made up and resets when it restarts.

**[See Bookable in action](https://csjony.github.io/bookable/)**: screenshots of every screen, taken by CI from the running app on every push.

[![Every room's day on one timeline](https://csjony.github.io/bookable/shots/rooms.png)](https://csjony.github.io/bookable/)

In demo mode (`APP_DEMO=1`) the app loads Northwind's Berlin office at every start: two floors, six rooms with their kit, 22 desks in team areas, 22 people, four weeks of history with check-ins and no-shows, weekly meetings, and two weeks ahead, all built around the moment the server starts. Things to try: sign in as Maya and check in to her next meeting, drag across a free stretch of a room to book it, book a free desk on the floor plan, or sign in as Sam to see the usage insights.

## What people can do

| Screen | |
|---|---|
| Today | Your next meeting with its check-in, your desk, who from your team is in, and "a room for 4 for 30 minutes, now" in one click |
| Rooms | Every room's day side by side; drag across free time to book; other people's meetings show only as busy |
| Desks | Floor plans with free desks in green and colleagues by name, so you can sit with your team |
| Find a room | Free for the whole time, fits everyone, has the screen or video kit you need, smallest first; if nothing fits, the nearest free times |
| My bookings | Check in, change the time, cancel one week or the whole weekly series |
| Insights (admins) | Room use by weekday and hour, desks by weekday, no-show rate, hours given back, and rooms consistently too big for their meetings |


## No double bookings, by construction

The rule lives in the database, not only in PHP:

```sql
ALTER TABLE bookings ADD CONSTRAINT bookings_no_overlap
    EXCLUDE USING gist (space_id WITH =, tstzrange(starts_at, ends_at, '[)') WITH &&)
    WHERE (status = 'confirmed');

ALTER TABLE bookings ADD CONSTRAINT bookings_owner_no_overlap
    EXCLUDE USING gist (owner_email WITH =, kind WITH =, tstzrange(starts_at, ends_at, '[)') WITH &&)
    WHERE (status = 'confirmed');
```

The second constraint lets a person hold a desk for the day and a meeting room at the same time, but never two rooms or two desks. Each booking carries a copy of its space's kind for exactly this.

Checking "is it free?" and then inserting leaves a gap where two requests both see a free slot. With the constraints, PostgreSQL rejects the second insert atomically (SQLSTATE `23P01`); the API turns that into `409 Conflict` and lists what holds the space, as times only, so nobody learns who booked it. Bookings are half-open `[start, end)`, so 10:00 to 11:00 and 11:00 to 12:00 sit back to back. Cancelling a booking, or a room being released as a no-show, frees the slot at once, because the constraints only cover confirmed bookings. Moving a booking to new times goes through the same rules and the same constraints. PostgreSQL checks an exclusion constraint after the row is in, so two overlapping inserts at the same moment can end up waiting for each other until one dies with a deadlock error, a second later. The data stays right, but that person would see a server error. So bookings for one space, and by one person, take turns with advisory locks: every loser gets the 409 at once. Check-in, moving and cancelling lock the booking's row first, so a room can't be released and checked into at the same moment.

A test inserts an overlapping row with plain SQL to show the database refuses it even without the application.

Doctrine can't describe exclusion constraints, so a small schema listener tells its tools they belong there; `doctrine:schema:validate` stays clean and no future migration diff drops them.

## Booking rules

Checked before anything reaches the database, each with a code and a sentence:

| Code | Rule |
|---|---|
| `outside_hours`, `closed_day` | Within the space's opening hours and days, in the space's own time zone, and not on a public holiday (`PUBLIC_HOLIDAYS`: Berlin's calendar, or none) |
| `not_on_slot` | Starts and ends on the quarter hour; times carry their offset, as in `2027-01-05T10:00:00+01:00` |
| `too_long` | Rooms up to 4 hours, desks up to 10 |
| `spans_days` | Starts and ends on the same day |
| `in_the_past`, `too_far_ahead` | From now up to 60 days ahead |
| `over_capacity`, `attendees` | Between 1 and the room's capacity |
| `space_inactive` | The space is open for booking |

```json
{
  "type": "about:blank",
  "title": "The booking breaks a rule.",
  "status": 422,
  "violations": [
    { "code": "outside_hours", "message": "Fjord is open 08:00 to 18:00." },
    { "code": "over_capacity", "message": "Fjord fits 6 people." }
  ]
}
```

## API

Every request needs `Authorization: Bearer <token>`. Tokens are created on the server and only their SHA-256 hash is stored:

```bash
php bin/console app:token:create ana@example.com            # a person
php bin/console app:token:create facilities@example.com --admin
php bin/console app:token:revoke ana@example.com            # every token Ana has, at once
```

| Method | Path | |
|---|---|---|
| GET | `/api/spaces?kind=room&capacity=6` | Spaces that fit |
| POST | `/api/spaces` | Add a space (admins) |
| GET | `/api/spaces/{id}/availability?date=2027-01-05` | Free windows that day, from now on |
| GET | `/api/spaces/{id}/bookings?date=2027-01-05` | When it's busy; title and owner only for your own bookings |
| POST | `/api/bookings` | `{"space_id", "starts_at", "ends_at", "title", "attendees"}` |
| GET | `/api/bookings/mine` | Your upcoming bookings |
| DELETE | `/api/bookings/{id}` | Cancel (the owner, or an admin) |
| GET | `/api/me` | Who you are |
| GET | `/api/rooms/day?date=` | Every room's bookings that day (details only for your own) |
| GET | `/api/desks?date=` | Every desk, where it is on its floor plan, and who sits there |
| GET | `/api/find?date=&from=&to=&people=&amenities=screen,video` | Rooms free for the whole time, smallest first, or the nearest free times |
| POST | `/api/bookings` with `"weeks": 4` | The same slot every week; weeks that can't be booked come back as `skipped` with the reason |
| PATCH | `/api/bookings/{id}` | New times, same rules |
| POST | `/api/bookings/{id}/check-in` | From 15 minutes before the start until the end |
| DELETE | `/api/bookings/series/{id}` | Cancel the upcoming weeks of a series |
| GET | `/api/insights?weeks=4` | Usage report (admins) |

Errors are RFC 9457 problem details; invalid bodies list each field.

### Check-in and no-shows

A room booking has to be checked into between 15 minutes before and 15 minutes after its start. If nobody does, the booking becomes `released` and the room is free again, so a meeting that didn't happen doesn't block the room all afternoon. The release is one `UPDATE` that runs before every API request (so answers are always current without a scheduler), and `php bin/console app:bookings:release` does the same from cron. Released bookings feed the no-show rate in the insights.

## Run it

```bash
docker run -d --name bookable-db -e POSTGRES_USER=bookable -e POSTGRES_PASSWORD=bookable -p 5435:5432 postgres:18-alpine
composer install
php bin/console doctrine:migrations:migrate
APP_DEMO=1 php bin/console app:demo:reset      # optional: demo office and two demo tokens
php -S 127.0.0.1:8000 -t public public/index.php   # web app on http://127.0.0.1:8000
```

The Docker image migrates on start (`bin/docker-start`), listens on `$PORT` when a host sets it, and with `APP_DEMO=1` reloads the demo data each time it starts.

## Tests and checks

```bash
php bin/console doctrine:database:create --env=test
php bin/console doctrine:migrations:migrate --env=test
vendor/bin/phpunit        # rules, every endpoint, the constraints, the race, privacy of other people's bookings
vendor/bin/phpstan analyse
```

Tests run at a fixed moment through Symfony's `MockClock`, so "in the past" and "today's availability" are stable. CI runs PHPStan, the container lint, the migrations and schema validation, the tests against PostgreSQL, and then builds the FrankenPHP image and checks it serves a signed-in request.

## Layout

```
src/Booking/       BookingPolicy (pure rules), BookingService (book, cancel, availability)
src/Controller/    spaces and bookings endpoints, the web app's page and demo config
src/Command/       app:token:create, app:token:revoke, app:demo:reset, app:bookings:release
src/Insights/      usage report: room use, desks by weekday, no-shows, oversized rooms
public/app/        the web app (plain JavaScript, no build step)
src/Dto/           request bodies with validation
src/Entity/        Space, Booking, ApiToken
src/Security/      access-token handler
src/EventListener/ problem details, keeping the exclusion constraints in Doctrine's view
migrations/        schema with exclusion constraints
tests/             unit, API and race tests (rules, every endpoint, check-in and release with a moving clock, the demo data)
```

## License

MIT
