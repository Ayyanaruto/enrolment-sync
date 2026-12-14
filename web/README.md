# Enrolment Sync — web

React (Vite + TypeScript, strict) UI for the enrolment import API.

## Develop

```sh
npm install
npm run dev
```

Requests to `/api` are proxied to the PHP API — `http://localhost:8080` by default,
or `API_URL` when set (used by `docker-compose.yml`).

## Test / build

```sh
npm run test
npm run build
```
