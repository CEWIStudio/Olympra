FROM python:3.13-alpine
WORKDIR /app
COPY index.html /app/index.html
USER 65534
EXPOSE 8080
HEALTHCHECK --interval=10s --timeout=3s CMD python -c "import urllib.request; urllib.request.urlopen('http://127.0.0.1:8080')"
CMD ["python", "-m", "http.server", "8080", "--bind", "0.0.0.0"]
