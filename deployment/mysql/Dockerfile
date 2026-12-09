# MySQL 8.4 LTS - Plataforma Ficha Clinica
FROM debian@sha256:ab3b3c8c5159eebfca4376430132d53c4d425f869c765ecbe47177a030da575d AS gosu-builder
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates curl git && rm -rf /var/lib/apt/lists/*
RUN curl -fsSL https://go.dev/dl/go1.27.5.linux-amd64.tar.gz -o /tmp/go.tar.gz && echo 174b28eaedab04ef98bf14ee72d24122d14f66fcde618c76028b61d9f88fff91 /tmp/go.tar.gz | sha256sum -c - && tar -C /usr/local -xzf /tmp/go.tar.gz && rm /tmp/go.tar.gz
ENV PATH=/usr/local/go/bin:$PATH
ENV CGO_ENABLED=0 GOOS=linux GOARCH=amd64 GOTOOLCHAIN=local
WORKDIR /src/gosu
RUN git init && git remote add origin https://github.com/tianon/gosu.git && git fetch --depth 1 origin 29b939aa5bd4dc588af765b8248f6e39150d2565 && git checkout --detach FETCH_HEAD && git rev-parse HEAD | grep -Fx 29b939aa5bd4dc588af765b8248f6e39150d2565
RUN go version && go mod download && go mod verify && go test ./...
RUN mkdir -p /out && go build -trimpath -buildvcs=true -ldflags=-w -o /out/gosu . && go version -m /out/gosu && /out/gosu --version && /out/gosu nobody id
FROM mysql@sha256:32e5836cf9530d670b55a27114f647c7d6bca27efacb87b47f83b41e7362c378 AS mysql-source
USER root
COPY --chown=0:0 --chmod=0644 tls.cnf /etc/mysql/conf.d/tls.cnf
RUN set -eu; rpm -e --test mysql-shell; rpm -e mysql-shell; if test -d /usr/lib/mysqlsh; then residual=$(find /usr/lib/mysqlsh -type f ! -name "*.pyc" -print -quit); test -z "$residual"; links=$(find /usr/lib/mysqlsh -type l -print -quit); test -z "$links"; rm -rf /usr/lib/mysqlsh; fi; test ! -e /usr/lib/mysqlsh; test ! -L /usr/lib/mysqlsh
COPY --from=gosu-builder /out/gosu /usr/local/bin/gosu
RUN chmod 0755 /usr/local/bin/gosu && gosu --version && gosu mysql id && mysqld --version && mysql --version && mysqldump --version && mysqladmin --version && bash -n /usr/local/bin/docker-entrypoint.sh && gosu mysql mysqld --validate-config

# Runtime final MySQL
# SEC-PROD-018: Oracle Linux 9 zstd security update
RUN microdnf upgrade -y libzstd zstd && microdnf clean all && rpm -q libzstd zstd && rpm -q libzstd-1.5.5-1.el9_9.1 zstd-1.5.5-1.el9_9.1 && gosu mysql mysqld --validate-config

FROM scratch AS mysql-runtime
COPY --from=mysql-source / /
ENV PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
ENV GOSU_VERSION=1.20
ENV MYSQL_MAJOR=8.4
ENV MYSQL_VERSION=8.4.13.1-1.el9
USER root
WORKDIR /
EXPOSE 3306 33060
VOLUME ["/var/lib/mysql"]
ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["mysqld"]
