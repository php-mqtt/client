FROM alpine:3.20@sha256:d9e853e87e55526f6b2917df91a2115c36dd7c696a35be12163d44e6e2a4b6bc

RUN apk add --no-cache tinyproxy=1.11.2-r0

COPY tinyproxy.conf /etc/tinyproxy/tinyproxy.conf

USER tinyproxy

EXPOSE 3128

HEALTHCHECK --interval=2s --timeout=5s --retries=30 --start-period=2s \
    CMD nc -z 127.0.0.1 3128 || exit 1

ENTRYPOINT ["tinyproxy", "-d", "-c", "/etc/tinyproxy/tinyproxy.conf"]
