FROM nginx:stable-alpine

RUN apk add --no-cache tzdata

ENV TZ=Europe/Skopje
RUN ln -snf /usr/share/zoneinfo/$TZ /etc/localtime && echo $TZ > /etc/timezone

# Same uid/gid as the php container, so both read the bind-mounted ./src the same way.
RUN addgroup -g 1000 laravel && adduser -G laravel -g laravel -s /bin/sh -D laravel

RUN touch /var/run/nginx.pid && \
    chown -R laravel:laravel /var/run/nginx.pid /var/cache/nginx /var/log/nginx

COPY ./nginx/nginx.conf /etc/nginx/nginx.conf
COPY ./nginx/default.conf /etc/nginx/conf.d/default.conf

WORKDIR /var/www/html

USER laravel

EXPOSE 8080
