FROM mysql:9.5.0

ENV TZ=Europe/Skopje
RUN ln -snf /usr/share/zoneinfo/$TZ /etc/localtime && echo $TZ > /etc/timezone

RUN mkdir -p /var/log/mysql

COPY mysql_conf/my.conf /etc/mysql/conf.d/custom.cnf
# MySQL ignores a world-writable config file.
RUN chmod 644 /etc/mysql/conf.d/custom.cnf
