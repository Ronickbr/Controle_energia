FROM php:8.2-apache

# Instalar dependências do sistema e extensões PHP
RUN apt-get update && apt-get install -y \
    libzip-dev \
    zip \
    && docker-php-ext-install pdo pdo_mysql \
    && docker-php-ext-enable pdo_mysql

# Habilitar módulo rewrite do Apache (útil para URLs amigáveis)
RUN a2enmod rewrite

# Copiar o código da aplicação para o contêiner
COPY . /var/www/html/

# Definir permissões adequadas
RUN chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html

# Configurar o diretório de trabalho
WORKDIR /var/www/html

# Expor a porta 80
EXPOSE 80

# Iniciar o Apache
CMD ["apache2-foreground"]