#!/bin/bash
# test_api.sh - Smoke test untuk backend PHP
# Usage: bash tests/test_api.sh [BASE_URL]
#
# Example: bash tests/test_api.sh http://localhost:8080
#          bash tests/test_api.sh https://staging.ypwilutim.com

set -euo pipefail

BASE_URL="${1:-http://localhost:8080}"
API_URL="${BASE_URL%/}/api.php"

echo "=== Testing API at: $API_URL ==="
echo ""

# Colors
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

PASS=0
FAIL=0

# -------------------------------------------------------------------
# Helper: test GET
# -------------------------------------------------------------------
test_get() {
    local name="$1"
    local action="$2"
    local expected_status="$3"
    shift 3
    local params="$@"

    local url="${API_URL}?action=${action}${params}"
    local response
    response=$(curl -s -w "\n%{http_code}" "$url")
    local http_code=$(echo "$response" | tail -1)
    local body=$(echo "$response" | head -n -1)

    if [ "$http_code" = "200" ] && echo "$body" | grep -q "\"status\":\"$expected_status\""; then
        echo -e "${GREEN}PASS${NC} $name (GET $action)"
        PASS=$((PASS + 1))
    else
        echo -e "${RED}FAIL${NC} $name (GET $action) - HTTP $http_code"
        echo "  Response: $body"
        FAIL=$((FAIL + 1))
    fi
}

# -------------------------------------------------------------------
# Helper: test POST
# -------------------------------------------------------------------
test_post() {
    local name="$1"
    local payload="$2"
    local expected_status="$3"

    local response
    response=$(curl -s -w "\n%{http_code}" -X POST -H "Content-Type: application/json" -d "$payload" "$API_URL")
    local http_code=$(echo "$response" | tail -1)
    local body=$(echo "$response" | head -n -1)

    if [ "$http_code" = "200" ] && echo "$body" | grep -q "\"status\":\"$expected_status\""; then
        echo -e "${GREEN}PASS${NC} $name (POST)"
        PASS=$((PASS + 1))
    else
        echo -e "${RED}FAIL${NC} $name (POST) - HTTP $http_code"
        echo "  Response: $body"
        FAIL=$((FAIL + 1))
    fi
}

# -------------------------------------------------------------------
# Helper: test with token
# -------------------------------------------------------------------
test_with_token() {
    local name="$1"
    local method="$2"
    local action="$3"
    local token="$4"
    local expected_status="$5"
    shift 5
    local extra="$@"

    local url="${API_URL}?action=${action}"
    local response

    if [ "$method" = "GET" ]; then
        response=$(curl -s -w "\n%{http_code}" "${url}&token=${token}${extra}")
    else
        local payload="{\"action\":\"${action}\",\"token\":\"${token}\"${extra}}"
        response=$(curl -s -w "\n%{http_code}" -X POST -H "Content-Type: application/json" -d "$payload" "$API_URL")
    fi

    local http_code=$(echo "$response" | tail -1)
    local body=$(echo "$response" | head -n -1)

    if [ "$http_code" = "200" ] && echo "$body" | grep -q "\"status\":\"$expected_status\""; then
        echo -e "${GREEN}PASS${NC} $name ($method $action)"
        PASS=$((PASS + 1))
    else
        echo -e "${RED}FAIL${NC} $name ($method $action) - HTTP $http_code"
        echo "  Response: $body"
        FAIL=$((FAIL + 1))
    fi
}

# -------------------------------------------------------------------
# Public actions (no auth)
# -------------------------------------------------------------------
echo "--- Public Actions ---"

test_get "Ping" "ping" "ok"

test_get "Get Config" "getConfig" "success"

test_get "Get Rundown" "getRundown" "success"

test_get "Get Media (all)" "getMedia" "success" "&status=all"

test_get "Get Media (published)" "getMedia" "success" "&status=published"

test_get "Get Media (with limit)" "getMedia" "success" "&limit=5"

test_get "Get Album Stats" "getAlbumStats" "success"

test_get "Get Comments (empty)" "getComments" "success" "&batch_id=nonexistent"

# -------------------------------------------------------------------
# Auth: login
# -------------------------------------------------------------------
echo ""
echo "--- Auth ---"

# Login as admin
ADMIN_TOKEN=$(curl -s -X POST -H "Content-Type: application/json" \
    -d '{"action":"login","username":"admin","password":"admin2026"}' \
    "$API_URL" | jq -r '.token // empty' 2>/dev/null || echo "")

if [ -n "$ADMIN_TOKEN" ] && [ "$ADMIN_TOKEN" != "null" ]; then
    echo -e "${GREEN}PASS${NC} Login admin (got token)"
    PASS=$((PASS + 1))
else
    echo -e "${RED}FAIL${NC} Login admin - no token returned"
    FAIL=$((FAIL + 1))
    ADMIN_TOKEN=""
fi

# Login as media
MEDIA_TOKEN=$(curl -s -X POST -H "Content-Type: application/json" \
    -d '{"action":"login","username":"malili1","password":"media2026"}' \
    "$API_URL" | jq -r '.token // empty' 2>/dev/null || echo "")

if [ -n "$MEDIA_TOKEN" ] && [ "$MEDIA_TOKEN" != "null" ]; then
    echo -e "${GREEN}PASS${NC} Login media (got token)"
    PASS=$((PASS + 1))
else
    echo -e "${RED}FAIL${NC} Login media - no token returned"
    FAIL=$((FAIL + 1))
    MEDIA_TOKEN=""
fi

# Verify session
if [ -n "$ADMIN_TOKEN" ]; then
    test_get "Verify Session (admin)" "verifySession" "success" "&token=${ADMIN_TOKEN}"
fi

# -------------------------------------------------------------------
# Admin actions
# -------------------------------------------------------------------
echo ""
echo "--- Admin Actions ---"

if [ -n "$ADMIN_TOKEN" ]; then
    test_with_token "Get Users (admin)" "GET" "getUsers" "$ADMIN_TOKEN" "success"
    test_with_token "Get Stats (admin)" "GET" "getStats" "$ADMIN_TOKEN" "success"
    test_with_token "Get Task Progress (admin)" "GET" "getTaskProgress" "$ADMIN_TOKEN" "success"
    test_with_token "Get Audit Log (admin)" "GET" "getAuditLog" "$ADMIN_TOKEN" "success"
    test_with_token "Get Comments All (admin)" "GET" "getComments" "$ADMIN_TOKEN" "success" "&all=true"
fi

# -------------------------------------------------------------------
# Media actions
# -------------------------------------------------------------------
echo ""
echo "--- Media Actions ---"

if [ -n "$MEDIA_TOKEN" ]; then
    test_with_token "Get My Progress (media)" "GET" "getMyProgress" "$MEDIA_TOKEN" "success"
fi

# -------------------------------------------------------------------
# Social actions
# -------------------------------------------------------------------
echo ""
echo "--- Social Actions ---"

test_post "Like Album (invalid)" '{"action":"likeAlbum","batch_id":"nonexistent","visitor_id":"testvisitor1"}' "error"

test_post "Unlike Album (invalid)" '{"action":"unlikeAlbum","batch_id":"nonexistent","visitor_id":"testvisitor1"}' "error"

test_post "Track View (invalid)" '{"action":"trackView","batch_id":"nonexistent","visitor_id":"testvisitor1"}' "error"

test_post "Add Comment (invalid album)" '{"action":"addComment","batch_id":"nonexistent","visitor_id":"testvisitor1","name":"Test","text":"Hello"}' "error"

# -------------------------------------------------------------------
# Write actions (require transaction)
# -------------------------------------------------------------------
echo ""
echo "--- Write Actions ---"

if [ -n "$ADMIN_TOKEN" ]; then
    test_post "Add Rundown (missing fields)" '{"action":"addRundown","token":"'"$ADMIN_TOKEN"'"}' "error"
    test_post "Update Rundown (missing fields)" '{"action":"updateRundown","token":"'"$ADMIN_TOKEN"'"}' "error"
    test_post "Delete Rundown (invalid id)" '{"action":"deleteRundown","token":"'"$ADMIN_TOKEN"'","id":"nonexistent"}' "error"
    test_post "Update Config (empty)" '{"action":"updateConfig","token":"'"$ADMIN_TOKEN"'","configs":{}}' "success"
fi

# -------------------------------------------------------------------
# Error cases
# -------------------------------------------------------------------
echo ""
echo "--- Error Cases ---"

test_post "Login (wrong password)" '{"action":"login","username":"admin","password":"wrongpass"}' "error"

test_post "Login (nonexistent user)" '{"action":"login","username":"nonexistent","password":"pass"}' "error"

test_get "Verify Session (no token)" "verifySession" "error" ""

test_get "Unknown action" "unknownAction" "error"

# -------------------------------------------------------------------
# Summary
# -------------------------------------------------------------------
echo ""
echo "=== Summary ==="
echo -e "  ${GREEN}Passed: $PASS${NC}"
echo -e "  ${RED}Failed: $FAIL${NC}"
echo ""

if [ "$FAIL" -gt 0 ]; then
    echo -e "${RED}Some tests failed!${NC}"
    exit 1
else
    echo -e "${GREEN}All tests passed!${NC}"
    exit 0
fi