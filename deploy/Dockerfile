FROM scratch
ARG REVISION
LABEL org.opencontainers.image.revision=$REVISION
ENV FACIFOLIO_CONFIG_PATH=/state/data/config/config.json PHPRC=/etc/php.ini PATH=/usr/bin:/usr/sbin
COPY rootfs/ /
WORKDIR /app
USER 33:33
EXPOSE 8080
CMD ["/usr/sbin/apache2", "-f", "/etc/apache2/apache.conf", "-DFOREGROUND"]
