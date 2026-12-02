# WhatsApp live-sync bridge. Shares ChatMind's storage volume (bridge key + session files).
FROM node:22-alpine
WORKDIR /app/bridge/whatsapp
COPY package.json ./
RUN npm install --omit=dev --no-audit --no-fund
COPY index.mjs ./
ENV CHATMIND_URL=http://chatmind
CMD ["node", "index.mjs"]
