web: php deploy/check-php.php && exec vendor/bin/heroku-php-nginx -C nginx.conf -F deploy/php-fpm.conf public/
worker: php deploy/check-php.php && php artisan queue:restart && exec php artisan queue:work database --daemon --sleep=3 --tries=3 --timeout=60 --queue=highest,high,medium,low,lowest,default
