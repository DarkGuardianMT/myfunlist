# MyFunList

## Introduction

MyFunList is an independent full-stack media tracking application under active development.
Discover books, movies, TV shows, and games, then organize and track them in a private account Library.

## Features

- Account registration, login, and logout.
- Book, movie, TV, and game discovery through external media APIs.
- Books field and language controls with provider result order preserved, without app-side title reranking. Google Books defaults to provider relevance; Open Library keeps catalogue relevance order.
- Public Media Detail pages with account Library controls and Add to List for saved entries.
- A persistent Library with media-specific statuses, filtering, sorting, and optional personal ratings from 0.5 to 10 in half-point steps.
- Custom Lists for organizing Library entries across media types.
- Tier Lists for ranking provider media and board-scoped custom entries, with PNG export.
- Private-by-default lists with optional read-only sharing links.
- Private profiles with display-name editing and password changes.
- Optional import of legacy browser Library data, preserving the browser copy for recovery.
- Light and dark themes with responsive navigation.

## Tech Stack

| Layer | Technologies |
| --- | --- |
| Frontend | Vue 3, Vue Router, Vite, JavaScript, CSS |
| Backend | PHP 8.2+, Composer, PDO |
| Database | MySQL / MariaDB |
| Testing | Node.js test runner, Vue Test Utils, jsdom, PHP scripts, Playwright |

## Architecture

The Vue frontend lives in `src/`; the structured PHP JSON API lives in `backend/` under `/api/v1`.
Account data is stored in MySQL/MariaDB, with shared media metadata kept separate from each user's tracking data.
Authentication uses server-side sessions, HttpOnly cookies, and CSRF protection; database-backed rate limits protect selected endpoints.

TMDB and RAWG requests run on the backend. Google Books search runs in the browser.
Local development uses Vite's API proxy; the planned production setup uses one HTTPS origin.

## Getting Started

Requirements: Node.js 24.15+, npm, PHP 8.2+ with `curl` and `pdo_mysql`, Composer,
and MariaDB 10.4 or MySQL 8.0.16+. Make `php` and `composer` available on your terminal's PATH.

1. From the repository root, install frontend dependencies:

   ```sh
   npm ci
   ```

2. Copy `backend/.env.example` to `backend/.env`. Configure your local database credentials,
   a random `RATE_LIMIT_SECRET` of at least 32 characters, and backend-only `TMDB_API_TOKEN` and `RAWG_API_KEY`.
   See the [development guide](docs/DEVELOPMENT.md#local-configuration) for key generation and optional Google Books configuration.
3. Start MySQL/MariaDB and create an empty local `myfunlist` database.
   Verify that `backend/.env` targets that database before running migrations. From `backend/`, run:

   ```sh
   composer install
   composer migrate:status
   composer migrate
   ```

4. Return to the repository root and start both development servers:

   ```sh
   npm run dev:full
   ```

   Open the Vite URL printed in the terminal. Ctrl+C stops both servers.

Keep real `.env` files and credentials out of Git. Every `VITE_` value is browser-visible;
never use frontend variables for private credentials. Use a local database for this setup.

## Project Status

Current staging, project priorities, and release gaps are in [Project context](PROJECT_CONTEXT.md).
Sharing includes Private, Unlisted and Public lists, opt-in public profiles, and Community discovery.
Password changes revoke other sessions. Public registration and account recovery remain separate work.

## Documentation

| Need | Reference |
| --- | --- |
| Agent working rules | [AGENTS.md](AGENTS.md), shared with Claude Code through [CLAUDE.md](CLAUDE.md) |
| Current baseline and agreed sequence | [Project context](PROJECT_CONTEXT.md) |
| Local setup, tests and API contracts | [Development](docs/DEVELOPMENT.md) |
| Hosting, release and recovery | [Deployment](docs/DEPLOYMENT.md) |
| UI implementation and local verification | [Design system](docs/UI_DESIGN_SYSTEM.md) and [Headless UI QA](docs/HEADLESS_UI_QA.md) |
| Earlier decisions, rollout evidence and QA reports | [Project history](docs/PROJECT_HISTORY.md) |

## Third-Party Services

| Service | Use |
| --- | --- |
| [Google Books](https://developers.google.com/books/docs/v1/using) | Book metadata and covers |
| [TMDB](https://developer.themoviedb.org/docs/faq) | Movie and TV metadata and artwork |
| [RAWG](https://rawg.io/apidocs) | Game metadata and artwork |

The application displays TMDB's logo and attribution notice, and RAWG backlinks where its data is used.
This product uses the TMDB API but is not endorsed or certified by TMDB.

Metadata and artwork remain subject to their owners' rights and provider terms.
Review provider plans and commercial-use permissions before monetizing the application.
This repository currently has no open-source license; the backend package is marked proprietary.
