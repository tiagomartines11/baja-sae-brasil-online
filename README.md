# Baja SAE Brasil Online

The web infrastructure for [Baja SAE Brasil](https://bajasaebrasil.net). This codebase runs:
  - Scoring system
  - Virtual queue system
  - Participation certificates
  - Discussion Forum
  - Discussion Forum for Fórmula SAE BRASIL

It's a real-world platform that real teams use during real competitions. It's also a work in progress — you'll find legacy code alongside modern code, and we're actively migrating the whole thing into a containerized stack with a modern frontend. Pull requests welcome.

## What's in here

This is a monorepo with four concerns:

- **`baja-php/`** — PHP application that powers scoring system, virtual queues, and participation certificate generation. Uses Propel ORM. This is most of the production-facing functionality today.
- **`baja-web/`** — The app at `app.<domain>`: a static SvelteKit site over the PHP API, and the home of new screens (login, judges' start page, results). Start with [its README](baja-web/README.md).
- **`baja-js/`** — Next.js frontend with the public landing page.
- **`baja-infra/`** — Docker Compose, nginx, MySQL, phpBB Dockerfiles, and the rest of the operational glue. One command spins up the whole stack locally.
- **`docs/`** — Architecture notes, dev workflow, anything that crosses the above directories.

## Getting started

You need:
- [Docker](https://docs.docker.com/get-docker/) with Docker Compose v2
- Linux, macOS, or Windows with WSL2

### Windows + WSL2 specifics

Docker Desktop must be told about your WSL distro before it can be used. Open Docker Desktop → Settings → Resources → WSL Integration, and toggle on the distro you'll use. Apply & Restart.

If `docker` commands give "permission denied" errors, add your user to the docker group:

```bash
sudo usermod -aG docker $USER
```

Then close and reopen your WSL terminal.

### Run the stack

```bash
git clone https://github.com/tiagomartines11/baja-sae-brasil-online.git
cd baja-sae-brasil-online/baja-infra

cp .env.example .env       # dev defaults work; edit if needed
docker compose up -d
```

### Add local hostnames

The stack uses subdomains of `baja.local`. Add this line to `/etc/hosts` (or your platform's equivalent):

```
127.0.0.1  baja.local app.baja.local forum.baja.local juiz.baja.local fila.baja.local resultados.baja.local certificado.baja.local forum.formula.local resultados.formula.local
```

### Verify

After ~60 seconds (first run includes image builds), visit:

- `http://baja.local/` — public landing page (Next.js)
- `http://app.baja.local/` — the app: login, start page, results
- `http://forum.baja.local/` — phpBB Baja
- `http://juiz.baja.local/` — judges dashboard
- `http://fila.baja.local/` — competition queue management
- `http://resultados.baja.local/` — public results
- `http://certificado.baja.local/` — certificate generator
- `http://resultados.formula.local/` — Fórmula SAE's results (empty until an event of its program is listed)

Test login: User `superadmin` has admin permission to the baja-php app, other seeded users (`juiz1`, `juiz2`, `capitao1`, `capitao2`, `equipe1`, `equipe2`, `orientador1`, and `orientador2`) can be used to test different permissions. All use  password `123456`. Don't ship that to prod.

## Contributing

The team uses a trunk-based workflow with a `develop` integration branch. See `docs/dev-workflow.md` for the full conventions: branch naming, PR review, deploy flow, and competition-week freeze policy. `docs/adr/` has the reasons behind the larger design decisions.

## License

See [LICENSE](LICENSE).

---

Maintained by the Baja SAE Brasil organizing committee. Questions, PRs, or "I want to help but don't know where to start" → open an issue.