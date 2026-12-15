# Clima — Context-Aware Weather Assistant

Clima is a weather assistant web application that helps users understand weather conditions and make practical daily decisions. The project combines a responsive weather dashboard, real-time weather data, user authentication, and personalized recommendation ideas.

This project is part of my Computer Science portfolio and is being developed step by step as a frontend, UI/UX, and full-stack learning project.

## Project Overview

Most weather applications show weather data, but users still need to interpret what the data means for their daily activities. Clima focuses on presenting weather information in a simple and practical way.

The application allows users to search for a city, view current weather conditions, and receive quick guidance such as what to wear, whether to carry an umbrella, and whether outdoor plans are suitable.

## Current Status

Clima is currently in active development.

Completed or working:
- User registration
- User login
- Logout
- Protected dashboard page
- Weather search by city
- Real-time weather data from OpenWeather API
- Dynamic dashboard values such as temperature, humidity, wind, and weather condition
- Recent searches saved in the browser
- Basic forecast panel connected to API data

In progress:
- Profile page HTML structure
- Sidebar layout for inner application pages
- Profile page CSS styling
- User preferences and profile editing
- Search history modal styling and polish

Planned:
- More complete profile management
- Store user preferences in MySQL
- Improve forecast, alerts, and recommendation logic
- Improve responsive behavior across all pages
- Deploy the application online

## Features

- Responsive landing page
- Signup and login pages
- PHP/MySQL authentication flow
- Protected weather dashboard
- City weather search
- Dynamic current weather display
- Forecast preview panel
- Recent search history
- Personalized recommendation cards
- Profile page structure in development
- Modular CSS and JavaScript organization

## Tech Stack

| Area | Technologies |
|---|---|
| Frontend | HTML5, CSS3, JavaScript |
| Backend | PHP |
| Database | MySQL |
| API | OpenWeather API |
| Tools | XAMPP, phpMyAdmin, Git, GitHub |
| Design | Figma, Lucide Icons |

## Main Pages

- `index.html` — landing page
- `signup.html` — user registration
- `login.html` — user login
- `app.html` — protected weather dashboard
- `profile.html` — user profile page structure in progress

## Saving Notification Settings

The notification screen now saves a logged-in user’s choices in MySQL.

```text
Profile toggle or quiet-hours select
        ↓
scripts/profile.js creates JSON
        ↓
backend/profile/update_notifications.php validates it
        ↓
user_preferences table stores it for the PHP session user
        ↓
backend/auth/session.php loads it on the next visit
```

### One-time database migration

If you already created the `clima_app` database before this change, open phpMyAdmin, select the `clima_app` database, open the **SQL** tab, and run [database/migrations/add_notification_settings.sql](database/migrations/add_notification_settings.sql) once.

For a new database, run [database/clima_app_schema.sql](database/clima_app_schema.sql) instead; it already includes these fields. Your current database already has the `bio` and `personal_tags` fields required by the Edit Personal Info form.

## Scheduled API data cleanup

The CLI maintenance script removes expired weather cache entries and rate-limit counters in bounded batches. It uses the application's database connection and removes up to 500 rows from each table per run. Active cache refresh leases are preserved, so a request that is still refreshing an entry is not interrupted by cleanup.

Run it manually from the project root:

```sh
php backend/maintenance/cleanup_api_data.php
```

For a deployed application, schedule it periodically with cron or the hosting provider's scheduler. Running it once per hour is a reasonable starting schedule. The scheduled command must use the same configured PHP environment as the application and have access to its database configuration and database. Adjust the schedule if a run regularly removes the full batch from either table, since more expired rows may then be waiting for a later run.

Example hourly cron entry (replace both paths with the server's actual paths):

```cron
0 * * * * /usr/bin/php /absolute/path/to/clima-weather-app/backend/maintenance/cleanup_api_data.php
```

## Docker and Render pilot configuration

The Docker image uses one Linux Apache/PHP 8.4 and Python 3 runtime because the Assistant, recommendation, and alert engines run as bounded Python subprocesses. It uses the committed `style/output.css`; Node.js is not needed in the running container. The image build copies the public pages/assets into Apache's document root and keeps PHP handlers, helpers, and Python engines outside that root. Apache maps only named PHP endpoints and denies all other paths. The health path `/healthz.php` is a liveness response only; it does not check TiDB, OpenWeather, or other dependencies.

Set these variables in the Render service's runtime environment. Do not put secret values in Docker build arguments, the Dockerfile, or committed files:

| Variable | Requirement |
|---|---|
| `APP_ENV` | Set to `production`. Render also sets `RENDER=true`; production configuration does not fall back to local PHP credentials. |
| `CLIMA_DB_HOST` | TiDB endpoint hostname. |
| `CLIMA_DB_PORT` | `4000` for the configured TiDB instance. |
| `CLIMA_DB_NAME` | `clima_app`. |
| `CLIMA_DB_USER` | Restricted, instance-prefixed runtime account. |
| `CLIMA_DB_PASSWORD` | Runtime account password. |
| `CLIMA_DB_CHARSET` | `utf8mb4`. |
| `CLIMA_DB_SSL_CA` | `/etc/ssl/certs/ca-certificates.crt` in this Debian-based image; TLS chain and hostname verification remain enabled. |
| `CLIMA_OPENWEATHER_API_KEY` | OpenWeather key. Production and Render require this environment setting. |
| `CLIMA_RATE_LIMIT_HMAC_KEY` | Stable, randomly generated secret with at least 32 bytes. |
| `CLIMA_TRUSTED_PROXIES` | Needed only for a non-Render proxy deployment whose immediate peer addresses have been verified. Render mode uses the documented Cloudflare client header instead. |
| `CLIMA_SESSION_IDLE_TIMEOUT_SECONDS` | Optional; defaults to 1800 seconds. |
| `CLIMA_SESSION_ABSOLUTE_LIFETIME_SECONDS` | Optional; defaults to 86400 seconds. |
| `PORT` | Supplied by Render; the container validates it and binds Apache to `0.0.0.0`. |

In Render's service settings, choose Docker, use the repository root Dockerfile, select `/healthz.php` as the HTTP health-check path, and provide secrets as runtime environment values or secret files. The health check intentionally performs no database or provider request. Render terminates public TLS at its edge and forwards the request to the web service over HTTP. [Render's private-network documentation states that Free web services can send private-network requests but cannot receive them](https://render.com/docs/private-network#private-network), so the current Free service has a public-ingress boundary. Render documents that Cloudflare supplies `CF-Connecting-IP` on public requests and rejects public requests that supply their own copy; Clima uses that single validated address for Render rate-limit identity and ignores `X-Forwarded-For` in Render mode. [Render's client-IP guidance](https://render.com/articles/host-pocketbase-on-render) also warns that private-network requests bypass Cloudflare. This trust rule depends on the service remaining on the Free plan and not gaining another inbound path; reassess it before upgrading or adding private-network callers. For HTTPS detection, Render requests require both `X-Forwarded-Proto: https` and a valid Cloudflare client address. Production cookies always use `Secure`, `HttpOnly`, and `SameSite=Lax`; local HTTP development remains supported.

Render Free web services sleep after 15 minutes without inbound traffic and can take about a minute to wake. Their filesystem is ephemeral, so PHP file-backed sessions can be lost when an instance restarts or spins down; users may need to sign in again. Free services share workspace usage limits and are intended for pilots rather than always-on production availability. Monitor instance hours, outbound traffic, builds, and provider quota.

The container does not run schema migrations or cleanup at startup. `backend/maintenance/cleanup_api_data.php` remains CLI-only and must not be exposed as an HTTP route. Render Free does not provide scheduled jobs; use a separately secured operator CLI process or review cleanup scheduling before the pilot grows. Never add a public maintenance endpoint.

The credential-free container verification workflow is `.github/workflows/container-verify.yml`. It builds without publishing an image, starts a local test container on a GitHub-hosted Linux runner, verifies runtime capabilities, Python subprocess execution, health/static routes and denied paths, and removes the test container. It uses no production secrets and does not connect to TiDB or external APIs. Docker is not installed on the current Mac, so this workflow must pass before treating the image as container-verified.

## Project Structure

clima-weather-app/
├── index.html                  
├── signup.html                 
├── login.html                  
├── app.html                   
├── profile.html                
├── api.php                     
│
├── backend/
│   ├── auth/                   
│   ├── config/
│   ├── helpers/                  
│   └── profile/                
│
├── database/
│   └── clima_app_schema.sql           
│
├── scripts/
│   ├── landing.js              
│   ├── app.js                  
│   ├── auth.js                 
│   ├── recommendation.js       
│   └── clima-pages.js          
│
├── style/
│   ├── main.css                
│   ├── app-pages.css           
│   ├── auth/                   
│   ├── dashboard/              
│   └── profile/                
│
└── assets/
    └── images/                 

The project is organized into separate folders for backend logic, database schema, JavaScript files, reusable styles, and page-specific CSS.

## What I Am Practicing

Through this project, I am improving my skills in:

- Translating Figma designs into responsive web pages
- Building modular CSS components
- Working with JavaScript DOM manipulation
- Fetching and displaying API data
- Creating PHP endpoints that return JSON
- Managing user authentication and sessions
- Connecting a web application to MySQL
- Organizing a project for GitHub and portfolio presentation

## Screenshots

### Landing Page

![Clima Landing Page](assets/images/landing-page.png)

### Wireframe 

![Clima Wireframe](assets/images/landing-page-wireframe.png)

Updated screenshots will be added as the dashboard and profile page are polished.


## Future Improvements

- Complete profile page styling
- Add profile editing functionality
- Add user preferences page
- Add forecast detail pages
- Add weather alert detail pages
- Add notification settings
- Save user preferences to MySQL
- Improve daily forecast data display
- Improve mobile responsiveness
- Deploy the application online

## Author

**Estelle Victorine**  
Computer Science student based in Klaipeda, Lithuania  
Interested in Frontend Development, UI/UX Engineering, and Product Design
