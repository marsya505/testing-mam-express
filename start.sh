#!/bin/sh
# Railway hanya menjalankan satu proses per service, jadi worker antrian (pengiriman WhatsApp)
# dijalankan di latar belakang dan web di latar depan. Kalau worker mati, redeploy untuk menghidupkannya lagi.
php artisan queue:work --sleep=3 --tries=3 &
exec php artisan serve --host=0.0.0.0 --port="${PORT:-8000}" --no-reload
