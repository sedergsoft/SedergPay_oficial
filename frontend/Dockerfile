FROM node:20-slim AS build
WORKDIR /app
COPY package*.json ./
RUN npm ci --include=optional
COPY . .
ARG VITE_AUTH_MODE=development
ARG VITE_API_BASE_URL=
ENV VITE_AUTH_MODE=${VITE_AUTH_MODE}
ENV VITE_API_BASE_URL=${VITE_API_BASE_URL}
RUN npm run build

FROM nginx:1.27-alpine
COPY --from=build /app/dist /usr/share/nginx/html
COPY nginx.conf /etc/nginx/conf.d/default.conf
EXPOSE 80
