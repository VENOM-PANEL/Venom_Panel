<?php

namespace Pterodactyl\Services\Eggs;

use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Nest;

/**
 * PaperMC retired the v2 API in favour of https://fill.papermc.io/v3.
 *
 * The upstream egg catalog is still shipping v2 installers, which download the
 * JSON error page from the retired endpoint and save it as server.jar. Java then
 * fails with "Invalid or corrupt jarfile server.jar". This service rewrites the
 * affected eggs to the v3 API and validates the downloaded file before finishing.
 */
class MinecraftEggRepairService
{
    /**
     * Download keys used by the v3 API for each project.
     */
    private const PROJECTS = [
        'Paper' => ['project' => 'paper', 'jar' => 'server.jar', 'version_var' => 'MINECRAFT_VERSION', 'key' => 'server:default', 'properties' => true],
        'Folia' => ['project' => 'folia', 'jar' => 'server.jar', 'version_var' => 'MINECRAFT_VERSION', 'key' => 'server:default', 'properties' => true],
        'Velocity' => ['project' => 'velocity', 'jar' => 'velocity.jar', 'version_var' => 'VELOCITY_VERSION', 'key' => 'application', 'properties' => false],
        'Waterfall' => ['project' => 'waterfall', 'jar' => 'waterfall.jar', 'version_var' => 'MINECRAFT_VERSION', 'key' => 'application', 'properties' => false],
        'Travertine' => ['project' => 'travertine', 'jar' => 'travertine.jar', 'version_var' => 'MINECRAFT_VERSION', 'key' => 'application', 'properties' => false],
    ];

    public function repair(Nest $nest): array
    {
        $results = [];

        foreach (self::PROJECTS as $name => $definition) {
            $egg = Egg::query()
                ->where('nest_id', $nest->id)
                ->where('name', $name)
                ->first();

            if (!$egg) {
                $results[$name] = 'missing';

                continue;
            }

            $script = $this->script($name, $definition);
            $images = (array) $egg->docker_images;
            $images = $this->ensureJavaImages($images);

            $egg->forceFill([
                'script_install' => $script,
                'script_container' => 'ghcr.io/parkervcp/installers:alpine',
                'script_entry' => 'ash',
                'docker_images' => $images,
            ])->save();

            $results[$name] = 'updated';
        }

        return $results;
    }

    private function ensureJavaImages(array $images): array
    {
        // Newest first so a freshly created server defaults to a runtime that
        // satisfies modern Minecraft (1.21+/26.x requires Java 21, 26.1+
        // requires Java 25). Keep any unrelated custom image afterwards.
        $standard = [
            'Java 25' => 'ghcr.io/pterodactyl/yolks:java_25',
            'Java 21' => 'ghcr.io/pterodactyl/yolks:java_21',
            'Java 17' => 'ghcr.io/pterodactyl/yolks:java_17',
            'Java 16' => 'ghcr.io/pterodactyl/yolks:java_16',
            'Java 11' => 'ghcr.io/pterodactyl/yolks:java_11',
            'Java 8' => 'ghcr.io/pterodactyl/yolks:java_8',
        ];

        $clean = $standard;
        foreach ($images as $label => $image) {
            $image = (string) $image;
            if (!str_starts_with($image, 'ghcr.io/') || in_array($image, $standard, true)) {
                continue;
            }

            if (!in_array($image, $clean, true)) {
                $clean[(string) $label] = $image;
            }
        }

        return $clean;
    }

    private function script(string $label, array $definition): string
    {
        $template = <<<'SH'
#!/bin/ash
# {{LABEL}} installer — PaperMC v3 API with server.jar validation.
# The old api.papermc.io/v2 endpoint is retired and returns JSON, which used to
# be saved as server.jar and caused "Invalid or corrupt jarfile".
set -eu

PROJECT="{{PROJECT}}"
USER_AGENT="Venom Panel/1.0"
JARFILE="${SERVER_JARFILE:-{{JAR}}}"
REQUESTED_VERSION="${{{VERSION_VAR}}:-latest}"
REQUESTED_BUILD="${BUILD_NUMBER:-latest}"
BASE="https://fill.papermc.io/v3/projects/${PROJECT}"

if [ -n "${DL_PATH:-}" ]; then
    DOWNLOAD_URL="${DL_PATH}"
elif [ -n "${DL_LINK:-}" ]; then
    DOWNLOAD_URL="${DL_LINK}"
else
    echo "Fetching the ${PROJECT} version list from ${BASE}"
    if ! PROJECT_JSON="$(curl -fsSL --retry 3 --user-agent "${USER_AGENT}" "${BASE}")"; then
        echo "ERROR: could not reach the PaperMC v3 API. Check the panel host's internet access."
        exit 1
    fi

    LATEST_VERSION="$(printf '%s' "${PROJECT_JSON}" | jq -r '[.versions | to_entries | .[0].value[] | select((ascii_downcase | test("snapshot|pre|rc")) | not)][0] // (.versions | to_entries | .[0].value[0])')"
    if [ -z "${LATEST_VERSION}" ] || [ "${LATEST_VERSION}" = "null" ]; then
        echo "ERROR: the PaperMC v3 API returned no versions for ${PROJECT}."
        exit 1
    fi

    if [ -z "${REQUESTED_VERSION}" ] || [ "${REQUESTED_VERSION}" = "latest" ]; then
        VERSION="${LATEST_VERSION}"
    elif printf '%s' "${PROJECT_JSON}" | jq -e --arg v "${REQUESTED_VERSION}" '.versions | any(.[]; index($v))' >/dev/null 2>&1; then
        VERSION="${REQUESTED_VERSION}"
    else
        echo "Version ${REQUESTED_VERSION} was not found; using latest ${LATEST_VERSION}."
        VERSION="${LATEST_VERSION}"
    fi

    echo "Fetching available builds for ${PROJECT} ${VERSION}"
    if ! BUILDS_JSON="$(curl -fsSL --retry 3 --user-agent "${USER_AGENT}" "${BASE}/versions/${VERSION}/builds")"; then
        echo "ERROR: could not fetch builds for ${PROJECT} ${VERSION}."
        exit 1
    fi

    LATEST_BUILD="$(printf '%s' "${BUILDS_JSON}" | jq -r '.[0].id // empty')"
    if [ -z "${LATEST_BUILD}" ]; then
        echo "ERROR: no builds are available for ${PROJECT} ${VERSION}."
        exit 1
    fi

    if [ -z "${REQUESTED_BUILD}" ] || [ "${REQUESTED_BUILD}" = "latest" ] || ! printf '%s' "${BUILDS_JSON}" | jq -e --arg b "${REQUESTED_BUILD}" 'any(.[]; (.id | tostring) == $b)' >/dev/null 2>&1; then
        BUILD="${LATEST_BUILD}"
    else
        BUILD="${REQUESTED_BUILD}"
    fi

    echo "Resolving ${PROJECT} ${VERSION} build ${BUILD}"
    if ! BUILD_JSON="$(curl -fsSL --retry 3 --user-agent "${USER_AGENT}" "${BASE}/versions/${VERSION}/builds/${BUILD}")"; then
        echo "ERROR: could not fetch ${PROJECT} ${VERSION} build ${BUILD}."
        exit 1
    fi

    DOWNLOAD_URL="$(printf '%s' "${BUILD_JSON}" | jq -r '.downloads."{{KEY}}".url // .downloads."server:default".url // .downloads.application.url // empty')"
    if [ -z "${DOWNLOAD_URL}" ] || [ "${DOWNLOAD_URL}" = "null" ]; then
        echo "ERROR: build ${BUILD} has no downloadable jar."
        exit 1
    fi

    echo "Downloading ${PROJECT} ${VERSION} build ${BUILD}"
    echo "${DOWNLOAD_URL}"
fi

cd /mnt/server

if [ -f "${JARFILE}" ]; then
    mv "${JARFILE}" "${JARFILE}.old"
fi

if ! curl -fSL --retry 3 --retry-delay 2 --user-agent "${USER_AGENT}" -o "${JARFILE}" "${DOWNLOAD_URL}"; then
    echo "ERROR: the jar download failed: ${DOWNLOAD_URL}"
    rm -f "${JARFILE}"
    exit 1
fi

if [ ! -s "${JARFILE}" ] || [ "$(head -c 2 "${JARFILE}")" != "PK" ]; then
    echo "ERROR: ${JARFILE} is not a valid jar (the download endpoint returned an error page)."
    head -c 300 "${JARFILE}" 2>/dev/null || true
    echo
    rm -f "${JARFILE}"
    exit 1
fi

if [ "{{PROPERTIES}}" = "1" ] && [ ! -f server.properties ]; then
    echo "Downloading a default server.properties"
    curl -fsSL --retry 3 --user-agent "${USER_AGENT}" -o server.properties \
        https://raw.githubusercontent.com/pterodactyl/game-eggs/main/minecraft/java/server.properties || true
fi

echo "Installation completed: ${JARFILE} ($(wc -c < "${JARFILE}") bytes)"
SH;

        return strtr($template, [
            '{{LABEL}}' => $label,
            '{{PROJECT}}' => $definition['project'],
            '{{JAR}}' => $definition['jar'],
            '{{VERSION_VAR}}' => $definition['version_var'],
            '{{KEY}}' => $definition['key'],
            '{{PROPERTIES}}' => $definition['properties'] ? '1' : '0',
        ]);
    }
}
