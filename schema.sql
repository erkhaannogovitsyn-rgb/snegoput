-- Снего-Путь · схема базы данных и демо-данные (MySQL 8, OSPanel)
-- api.php создаёт базу, таблицы и стартовые рейсы САМ при первом запросе.
-- Этот файл — для ручного импорта в phpMyAdmin и для сброса к демо-данным.
-- Внимание: импорт очищает заявки и рейсы (аккаунты и сессии не трогает).
CREATE DATABASE IF NOT EXISTS snegoput CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE snegoput;
CREATE TABLE IF NOT EXISTS reysy(
id INT AUTO_INCREMENT PRIMARY KEY,
napr VARCHAR(64) NOT NULL,
data DATETIME NOT NULL,
tip VARCHAR(16) NOT NULL DEFAULT 'зимник',
g BIGINT NOT NULL DEFAULT 0,          -- занятый вес, граммы
v BIGINT NOT NULL DEFAULT 0,          -- занятый объём, см³
lim_g BIGINT NOT NULL DEFAULT 4000000,  -- лимит 4 000 кг
lim_v BIGINT NOT NULL DEFAULT 16000000  -- лимит 16 м³ (отсек 5×2×1,6 м)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS zayavki(
id INT AUTO_INCREMENT PRIMARY KEY,
nomer VARCHAR(16) NOT NULL UNIQUE,    -- ЗА-XXXXXX
reys_id INT NULL,
napr VARCHAR(64) NOT NULL,
imya VARCHAR(120) NOT NULL,
kont VARCHAR(120) NOT NULL,
email VARCHAR(190) NULL,              -- NULL = гость
g BIGINT NOT NULL,
v BIGINT NOT NULL,
tovary INT NOT NULL DEFAULT 0,        -- стоимость товаров, ₽
dostavka INT NOT NULL DEFAULT 0,      -- доставка = max(вес×100, объём×25000), ₽
itogo INT NOT NULL DEFAULT 0,
sost TEXT NOT NULL,                   -- JSON-массив строк состава
status VARCHAR(24) NOT NULL DEFAULT 'НА РАССМОТРЕНИИ',
created_at DATETIME NOT NULL,
INDEX(status), INDEX(email), INDEX(reys_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS users(
id INT AUTO_INCREMENT PRIMARY KEY,
email VARCHAR(190) NOT NULL UNIQUE,
name VARCHAR(120) NOT NULL,
pass_hash VARCHAR(255) NOT NULL,      -- password_hash(), не открытый пароль
created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS sessions(
token CHAR(48) PRIMARY KEY,
email VARCHAR(190) NOT NULL,          -- 'disp' для диспетчера
role VARCHAR(8) NOT NULL,             -- client | disp | probe
created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Демо-данные: недельные рейсы. Первый Верхоянска заполнен на 3 900 кг / 15,85 м³
-- (сценарий защиты: свободно 100 кг / 0,15 м³ — груз 40 кг / 0,20 м³ не проходит по объёму).
DELETE FROM zayavki;
DELETE FROM reysy;
ALTER TABLE reysy AUTO_INCREMENT=1;
INSERT INTO reysy(napr,data,tip,g,v,lim_g,lim_v) VALUES
('Верхоянск',   DATE_ADD(NOW(), INTERVAL  7 DAY),'зимник',3900000,15850000,4000000,16000000),
('Верхоянск',   DATE_ADD(NOW(), INTERVAL 14 DAY),'зимник',0,0,4000000,16000000),
('Верхоянск',   DATE_ADD(NOW(), INTERVAL 21 DAY),'зимник',0,0,4000000,16000000),
('Оймякон',     DATE_ADD(NOW(), INTERVAL  7 DAY),'зимник',0,0,4000000,16000000),
('Оймякон',     DATE_ADD(NOW(), INTERVAL 14 DAY),'зимник',0,0,4000000,16000000),
('Тикси',       DATE_ADD(NOW(), INTERVAL  7 DAY),'зимник',0,0,4000000,16000000),
('Тикси',       DATE_ADD(NOW(), INTERVAL 14 DAY),'зимник',0,0,4000000,16000000),
('Батагай',     DATE_ADD(NOW(), INTERVAL 10 DAY),'зимник',0,0,4000000,16000000),
('Жиганск',     DATE_ADD(NOW(), INTERVAL 12 DAY),'зимник',0,0,4000000,16000000),
('Мирный',      DATE_ADD(NOW(), INTERVAL  9 DAY),'зимник',0,0,4000000,16000000),
('Нюрба',       DATE_ADD(NOW(), INTERVAL  8 DAY),'зимник',0,0,4000000,16000000),
('Чокурдах',    DATE_ADD(NOW(), INTERVAL 16 DAY),'зимник',0,0,4000000,16000000),
('Белая Гора',  DATE_ADD(NOW(), INTERVAL 15 DAY),'зимник',0,0,4000000,16000000),
('Усть-Нера',   DATE_ADD(NOW(), INTERVAL 11 DAY),'зимник',0,0,4000000,16000000);