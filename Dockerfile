# Optional: run the app in a container (also usable on hosts such as Render / Railway)
FROM php:8.3-cli
RUN docker-php-ext-install pdo_sqlite
WORKDIR /app
COPY . /app
RUN mkdir -p database && chmod 777 database
EXPOSE 8000
# On first start the tables are created automatically; register an account on the login page.
CMD ["php", "-S", "0.0.0.0:8000", "-t", "public"]
