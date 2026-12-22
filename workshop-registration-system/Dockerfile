FROM php:8.3-apache

# The app uses mysqli (not included in the base image)
RUN docker-php-ext-install mysqli

COPY . /var/www/html/

# Railway tells the container which port to listen on via $PORT
CMD ["sh", "-c", "sed -i \"s/Listen 80/Listen ${PORT:-80}/\" /etc/apache2/ports.conf && sed -i \"s/:80>/:${PORT:-80}>/\" /etc/apache2/sites-available/000-default.conf && apache2-foreground"]
