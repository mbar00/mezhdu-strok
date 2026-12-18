SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS td_genres (
    id SMALLINT UNSIGNED NOT NULL,
    text VARCHAR(191) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_td_genres_text (text)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS td_text_queue (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    genre_id SMALLINT UNSIGNED NOT NULL,
    text LONGTEXT NOT NULL,
    rules_json JSON NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT fk_td_text_queue_genre FOREIGN KEY (genre_id) REFERENCES td_genres (id),
    CONSTRAINT chk_td_text_length CHECK (CHAR_LENGTH(text) BETWEEN 2100 AND 3500),
    CONSTRAINT chk_td_rules_object CHECK (JSON_TYPE(rules_json) = 'OBJECT'),
    CONSTRAINT chk_td_rules_required CHECK (JSON_CONTAINS_PATH(rules_json, 'all', '$.title', '$.rules')
        AND JSON_CONTAINS_PATH(rules_json, 'one', '$.rules.direct_speech', '$.rules.subordinate', '$.rules.coordinate', '$.rules.nn'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS td_text_reservations (
    queue_id BIGINT UNSIGNED NOT NULL,
    token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expires_at TIMESTAMP(6) NOT NULL,
    PRIMARY KEY (queue_id),
    UNIQUE KEY uq_td_text_reservation_token (token),
    KEY idx_td_text_reservation_expiry (expires_at),
    CONSTRAINT fk_td_text_reservation_queue FOREIGN KEY (queue_id) REFERENCES td_text_queue (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

START TRANSACTION;
INSERT IGNORE INTO td_genres (id, text) VALUES
    (1, 'Русская классическая проза'),
    (2, 'Американская реалистическая проза'),
    (3, 'Английская викторианская проза'),
    (4, 'Французская романтическая проза'),
    (5, 'Скандинавская психологическая проза'),
    (6, 'Японская созерцательная проза'),
    (7, 'Латиноамериканский магический реализм'),
    (8, 'Историческая проза'),
    (9, 'Социальная проза'),
    (10, 'Семейная сага'),
    (11, 'Роман воспитания'),
    (12, 'Лирическая проза'),
    (13, 'Деревенская проза'),
    (14, 'Городская проза'),
    (15, 'Философская проза'),
    (16, 'Эпистолярная проза'),
    (17, 'Дневниковая проза'),
    (18, 'Юмористическая проза'),
    (19, 'Сатирическая проза'),
    (20, 'Приключенческая проза'),
    (21, 'Морские приключения'),
    (22, 'Путевая проза'),
    (23, 'Робинзонада'),
    (24, 'Вестерн'),
    (25, 'Археологические приключения'),
    (26, 'Классический детектив'),
    (27, 'Уютный детектив'),
    (28, 'Исторический детектив'),
    (29, 'Научно-фантастический детектив'),
    (30, 'Мистический рассказ'),
    (31, 'Готическая проза'),
    (32, 'Сказочная проза'),
    (33, 'Литературная притча'),
    (34, 'Аллегорическая проза'),
    (35, 'Эпическое фэнтези'),
    (36, 'Городское фэнтези'),
    (37, 'Славянское фэнтези'),
    (38, 'Историческое фэнтези'),
    (39, 'Уютное фэнтези'),
    (40, 'Научная фантастика'),
    (41, 'Космическая фантастика'),
    (42, 'Социальная фантастика'),
    (43, 'Киберпанк'),
    (44, 'Стимпанк'),
    (45, 'Соларпанк'),
    (46, 'Фантастика о путешествиях во времени'),
    (47, 'Альтернативная история'),
    (48, 'Утопическая проза'),
    (49, 'Экологическая проза'),
    (50, 'Анималистическая проза');
COMMIT;
