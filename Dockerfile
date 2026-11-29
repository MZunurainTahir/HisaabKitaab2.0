FROM php:8.3-cli

WORKDIR /app

RUN apt-get update && apt-get install -y --no-install-recommends \
    libsqlite3-dev \
    && docker-php-ext-install pdo_sqlite \
    && rm -rf /var/lib/apt/lists/*

COPY . /app

EXPOSE 3000

CMD ["php", "-S", "0.0.0.0:3000", "-t", "public"]
