FROM nginx:1.27-alpine

LABEL org.opencontainers.image.authors="Dmitry Khomutov <poisoncorpsee@gmail.com>"

COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY public /var/www/html/public

EXPOSE 80
