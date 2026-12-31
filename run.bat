@echo off
title Mooding Face Engine (Port 8005)

cd /d "%~dp0face-engine"

set "PYTHON_EXE=.venv\Scripts\python.exe"
if not exist "%PYTHON_EXE%" set "PYTHON_EXE=python"

echo Menyalakan Mooding Face Engine...
echo Health Check : http://127.0.0.1:8005/health
echo.

"%PYTHON_EXE%" -m uvicorn app.main:app --host 127.0.0.1 --port 8005
if errorlevel 1 (
  echo.
  echo Face Engine berhenti dengan error.
  pause
)
