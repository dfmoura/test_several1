FROM python:3.12-slim
WORKDIR /app
COPY gateway.py .
RUN useradd -u 10001 gateway && mkdir /data && chown gateway /data
USER gateway
EXPOSE 8080
CMD ["python", "-u", "gateway.py"]
