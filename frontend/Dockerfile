# Stage 1: Build the React Application
FROM node:24-alpine AS build
WORKDIR /app
COPY package*.json ./
RUN npm ci --legacy-peer-deps
COPY . .
RUN npm run build

# Stage 2: Serve the application with Nginx
# At least 1.27.3: nginx.conf uses `resolve`.
FROM nginx:1.31-alpine
COPY --from=build /app/dist /usr/share/nginx/html
# Public assets can retain restrictive permissions from the source checkout.
# Nginx workers need read access to files and traversal access to directories.
RUN find /usr/share/nginx/html -type d -exec chmod 755 {} + \
    && find /usr/share/nginx/html -type f -exec chmod 644 {} +
# Copy custom Nginx configuration
COPY nginx.conf /etc/nginx/conf.d/default.conf
# nginx runs every script in this folder before it starts.
COPY --chmod=755 docker/runtime-config.sh /docker-entrypoint.d/40-runtime-config.sh
EXPOSE 80
CMD ["nginx", "-g", "daemon off;"]
