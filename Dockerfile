FROM php:8.2-fpm

ARG NODE_MAJOR=22
ARG INSTALL_PYTHON_ML_DEPS=true
ENV PORT=80
ENV PYTHONUNBUFFERED=1
ENV PYTHONDONTWRITEBYTECODE=1
ENV SPEAKREADY_PYTHON=/opt/speakready-python/bin/python
ENV LOCAL_SPEECH_PYTHON=/opt/speakready-python/bin/python
ENV LOCAL_FEEDBACK_MODEL_PYTHON=/opt/speakready-python/bin/python
ENV QUESTION_RECOMMENDER_PYTHON=/opt/speakready-python/bin/python
ENV PATH="/opt/speakready-python/bin:${PATH}"

# Install system dependencies
RUN apt-get update && apt-get install -y \
    build-essential \
    git \
    gosu \
    curl \
    ca-certificates \
    ffmpeg \
    poppler-utils \
    libgomp1 \
    libcurl4-openssl-dev \
    libfreetype6-dev \
    libjpeg62-turbo-dev \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    libpq-dev \
    libzip-dev \
    zip \
    unzip \
    nginx \
    dos2unix \
    python3 \
    python3-pip \
    python3-venv \
    && curl -fsSL https://deb.nodesource.com/setup_${NODE_MAJOR}.x | bash - \
    && apt-get install -y nodejs \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Install PHP extensions. JPEG support is required because the account photo
# cropper submits JPEGs and ProfilePhotoStorage re-encodes every upload.
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo_mysql pdo_pgsql mbstring exif pcntl bcmath gd zip curl opcache

# Allow long-running admin generation requests without PHP-FPM ending the worker first.
RUN { \
        echo "max_execution_time=240"; \
        echo "max_input_time=240"; \
        echo "memory_limit=512M"; \
        echo "upload_max_filesize=55M"; \
        echo "post_max_size=60M"; \
    } > /usr/local/etc/php/conf.d/99-app-timeouts.ini \
    && { \
        echo "opcache.enable=1"; \
        echo "opcache.enable_cli=1"; \
        echo "opcache.memory_consumption=128"; \
        echo "opcache.interned_strings_buffer=16"; \
        echo "opcache.max_accelerated_files=20000"; \
        echo "opcache.validate_timestamps=1"; \
        echo "opcache.revalidate_freq=0"; \
        echo "opcache.save_comments=1"; \
    } > /usr/local/etc/php/conf.d/10-opcache.ini \
    && { \
        echo "[www]"; \
        echo "clear_env = no"; \
        echo "catch_workers_output = yes"; \
        echo "decorate_workers_output = no"; \
        echo "request_terminate_timeout = 300s"; \
    } > /usr/local/etc/php-fpm.d/zz-app-timeouts.conf

# Get latest Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Set working directory
WORKDIR /var/www

# Copy composer files first to leverage Docker cache
COPY composer.json composer.lock ./

# Fix any Windows line ending issues safely
RUN dos2unix composer.json composer.lock || true

# Install production PHP dependencies without memory limits.
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN php -d memory_limit=-1 /usr/bin/composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev --no-scripts

# Install the optional local Python runtime used by question recommendation and
# local model helpers. Keep it in a venv so Laravel can reference a stable path.
COPY requirements-question-recommender.txt ./
RUN python3 -m venv /opt/speakready-python \
    && /opt/speakready-python/bin/python -m pip install --no-cache-dir --upgrade pip setuptools wheel \
    && if [ "$INSTALL_PYTHON_ML_DEPS" = "true" ]; then \
        /opt/speakready-python/bin/python -m pip install --no-cache-dir --index-url https://download.pytorch.org/whl/cpu torch; \
        /opt/speakready-python/bin/python -m pip install --no-cache-dir -r requirements-question-recommender.txt; \
    fi

# Install frontend dependencies separately so Docker can cache them between app code changes.
COPY package.json package-lock.json ./
RUN npm ci

# Send Laravel logs to container stderr by default so container platforms can collect them
ENV LOG_CHANNEL=stderr
ENV LOG_EMERGENCY_PATH=php://stderr

# Copy existing application directory contents
COPY . /var/www

# Preserve bundled private datasets/models for first-run persistent volume seeding.
# A named volume mounted at /var/www/storage starts empty and hides image files.
RUN mkdir -p /var/www/storage-seed \
    && cp -a /var/www/storage/. /var/www/storage-seed/

# Build production frontend assets inside the image. public/build is intentionally
# ignored by Git/Docker context, so the image build needs this step.
RUN npm run build && rm -rf node_modules

# Copy Nginx config
COPY nginx.conf /etc/nginx/sites-enabled/default

# Set Laravel writable directory permissions
RUN mkdir -p \
    /var/www/storage/app/public \
    /var/www/storage/framework/cache/data \
    /var/www/storage/framework/sessions \
    /var/www/storage/framework/views \
    /var/www/storage/logs \
    /var/www/bootstrap/cache \
    && touch /var/www/storage/logs/laravel.log \
    && chown -R www-data:www-data /var/www/storage /var/www/bootstrap/cache \
    && chmod -R ug+rwX /var/www/storage /var/www/bootstrap/cache

# Dokploy/Traefik should route to the container's HTTP port 80.
EXPOSE 80

# Make the start script executable and fix line endings
RUN dos2unix /var/www/docker-start.sh && chmod +x /var/www/docker-start.sh

# Start Nginx and PHP-FPM
CMD ["/var/www/docker-start.sh"]
