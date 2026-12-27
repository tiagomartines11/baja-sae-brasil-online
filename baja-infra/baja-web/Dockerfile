# The sites (baja-web/): plain files built once and served by nginx, one folder
# for each site (html/baja/, html/formula/).
# Build context is the monorepo root (compose sets context: ..), as for
# baja-js, so the paths below are relative to it.

# Stage 1: build the files. Nothing of this stage reaches production except
# build/ and csp/.
FROM node:24-alpine AS builder
WORKDIR /app
COPY baja-web/package.json baja-web/package-lock.json baja-web/.npmrc ./
RUN npm ci --ignore-scripts
COPY baja-web/ ./
RUN npm run build

# Stage 2: nginx with the files. The same nginx version as the main one
# (docker-compose.yml).
FROM nginx:1.30.7-alpine
# Only these two are filled in at start; nginx's own $variables are left alone.
ENV NGINX_ENVSUBST_FILTER="^(BAJA_DOMAIN|APP_OFFLINE)$" APP_OFFLINE=on
RUN rm /etc/nginx/conf.d/default.conf
COPY baja-infra/baja-web/nginx/templates/ /etc/nginx/templates/
COPY --from=builder /app/csp/00-sites.conf /etc/nginx/conf.d/
COPY --from=builder /app/build/ /usr/share/nginx/html/
EXPOSE 80
