-- ChatMind schema (MySQL / MariaDB). Applied automatically on first run
-- when DB_DRIVER=mysql. Create the empty database first:
--   CREATE DATABASE chatmind CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci

CREATE TABLE users (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(120) NOT NULL,
    email         VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    locale        VARCHAR(8)   NOT NULL DEFAULT 'en',
    llm_model     VARCHAR(120) NULL,
    created_at    DATETIME     NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE conversations (
    id                 INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id            INT UNSIGNED NOT NULL,
    title              VARCHAR(255) NOT NULL,
    source             VARCHAR(20)  NOT NULL DEFAULT 'whatsapp',
    folder             VARCHAR(20)  NOT NULL DEFAULT 'other',
    me                 VARCHAR(255) NULL,
    participants_json  LONGTEXT     NOT NULL,
    message_count      INT UNSIGNED NOT NULL DEFAULT 0,
    first_at           DATETIME     NULL,
    last_at            DATETIME     NULL,
    stats_json         LONGTEXT     NULL,
    profile_json       LONGTEXT     NULL,
    profile_updated_at DATETIME     NULL,
    created_at         DATETIME     NOT NULL,
    KEY idx_conversations_user (user_id, last_at),
    CONSTRAINT fk_conversations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE messages (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    conversation_id INT UNSIGNED    NOT NULL,
    sender          VARCHAR(255)    NOT NULL,
    body            MEDIUMTEXT      NOT NULL,
    kind            VARCHAR(10)     NOT NULL DEFAULT 'text',
    sent_at         DATETIME        NULL,
    KEY idx_messages_conversation (conversation_id, id),
    CONSTRAINT fk_messages_conversation FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE replies (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    conversation_id INT UNSIGNED NOT NULL,
    incoming        TEXT         NOT NULL,
    reply           TEXT         NOT NULL,
    status          VARCHAR(10)  NOT NULL DEFAULT 'approved',
    tone            VARCHAR(20)  NULL,
    model           VARCHAR(120) NULL,
    created_at      DATETIME     NOT NULL,
    KEY idx_replies_conversation (conversation_id, status),
    CONSTRAINT fk_replies_conversation FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ip         VARCHAR(64)  NOT NULL,
    created_at DATETIME     NOT NULL,
    KEY idx_login_attempts_ip (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
