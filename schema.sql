CREATE TABLE listings (
    source       VARCHAR(50)  NOT NULL,
    external_id  VARCHAR(100) NOT NULL,
    title        VARCHAR(255) NOT NULL CHECK (LENGTH(title) <= 255),
    price_cents  INTEGER      NULL,
    url          VARCHAR(500) NOT NULL,
    status       VARCHAR(10)  NOT NULL,
    content_hash CHAR(64)     NOT NULL,
    PRIMARY KEY (source, external_id)
)
