@echo off
cd /d "%~dp0"
if not exist node_modules call npm install --omit=dev
node start.mjs
pause
