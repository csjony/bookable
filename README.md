# Bookable

Bookable is a room and desk booking app for an office: a JSON API with a small web app on top. People find a free space, book it, and cancel it; the API makes sure a space is never booked twice and that nobody holds two spaces at once, even when two requests arrive in the same millisecond.

- **PHP 8.4, Symfony 7.4 LTS** (attribute routing, `MapRequestPayload` DTOs with validation, access-token security)
- **Doctrine ORM 3** and migrations on **PostgreSQL**, with exclusion constraints doing the hard part
- **PHPUnit 12** against a real database, **PHPStan** level 8, a FrankenPHP production image

> Portfolio project, built with AI-assisted engineering.

## Demo

**[Open the live app](https://bookable-demo.onrender.com/)**: runs on a free server that sleeps when idle, so the first visit can take about a minute. The data is made up and resets when it restarts.

**[See Bookable in action](https://csjony.github.io/bookable/)**: screenshots of the web app taken on every push, and a link to the live app once it is hosted. In demo mode (`APP_DEMO=1`) the app loads an office with rooms, desks and other people's bookings at every start, and the sign-in page offers one-click demo users.

[![A room's day in Bookable, with booked and free time](https://csjony.github.io/bookable/shots/day.png)](https://csjony.github.io/bookable/)

## No double bookings, by construction

The rule lives in the database, not only in PHP:

```sql
ALTER TABLE bookings ADD CONSTRAINT bookings_no_overlap
    EXCLUDE USING gist (space_id WITH =, tstzrange(starts_at, ends_at, '[)') WITH &&)
    WHERE (status = 'confirmed');

ALTER TABLE bookings ADD CONSTRAINT bookings_owner_no_overlap
    EXCLUDE USING gist (owner_email WITH =, tstzrange(starts_at, ends_at, '[)') WITH &&)
    WHERE (status = 'confirmed');
```

Checking "is it free?" and then inserting leaves a gap where two requests both see a free slot. With the constraints, PostgreSQL rejects the second insert atomically (SQLSTATE `23P01`); the API turns that into `409 Conflict` and lists what holds the space, as times only, so nobody learns who booked it. Bookings are half-open `[start, end)`, so 10:00 to 11:00 and 11:00 to 12:00 sit back to back. Cancelling a booking frees the slot at once, because the constraints only cover confirmed bookings. A test inserts an overlapping row with plain SQL to show the database refuses it even without the application.

Doctrine can't describe exclusion constraints, so a small schema listener tells its tools they belong there; `doctrine:schema:validate` stays clean and no future migration diff drops them.

## Booking rules

Checked before anything reaches the database, each with a code and a sentence:

| Code | Rule |
|---|---|
| `outside_hours`, `closed_day` | Within the space's opening hours and days, in the space's own time zone |
| `not_on_slot` | Starts and ends on the quarter hour |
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

Errors are RFC 9457 problem details; invalid bodies list each field.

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
vendor/bin/phpunit        # rules, every endpoint, the constraints, privacy of other people's bookings
vendor/bin/phpstan analyse
```

Tests run at a fixed moment through Symfony's `MockClock`, so "in the past" and "today's availability" are stable. CI runs PHPStan, the container lint, the migrations and schema validation, the tests against PostgreSQL, and then builds the FrankenPHP image and checks it serves a signed-in request.

## Layout

```
src/Booking/       BookingPolicy (pure rules), BookingService (book, cancel, availability)
src/Controller/    spaces and bookings endpoints, the web app's page and demo config
src/Command/       app:token:create, app:demo:reset
public/app/        the web app (plain JavaScript, no build step)
src/Dto/           request bodies with validation
src/Entity/        Space, Booking, ApiToken
src/Security/      access-token handler
src/EventListener/ problem details, keeping the exclusion constraints in Doctrine's view
migrations/        schema with exclusion constraints
tests/             unit and API tests
```

## License

MIT
