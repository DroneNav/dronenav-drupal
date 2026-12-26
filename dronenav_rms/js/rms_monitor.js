
(function (Drupal, once) {
  'use strict';

  const sessions = new WeakMap();

  Drupal.behaviors.dronenavRmsMonitor = {
    attach(context) {
      once('dronenav-rms-monitor', '#dronenav-rms-monitor', context)
        .forEach((monitor) => {

          const containers = new Map();
          const dismissedFlights = new Set();
          let controller = null;
          let stopped = false;
          let inactivityClosed = false;
          let retryTimer = null;
          let retryDelay = 5000;

          const connectionStatus = document.createElement('div');
          connectionStatus.className = 'rms-connection-status';
          connectionStatus.setAttribute('role', 'status');
          connectionStatus.textContent = 'Connecting to RMS…';

          monitor.before(connectionStatus);

          function getContainer(ferId) {
            if (containers.has(ferId)) {
              return containers.get(ferId);
            }

            const panel = document.createElement('section');
            panel.className = 'rms-flight';

            const heading = document.createElement('h3');
            heading.textContent = ferId;

            fetch(
              Drupal.url(`rms/flight-plan-name/${encodeURIComponent(ferId)}`),
              {
                credentials: 'same-origin',
                cache: 'no-store',
              }
            )
              .then(response => response.ok ? response.json() : null)
              .then(data => {
                if (
                  data &&
                  typeof data.flight_plan_name === 'string' &&
                  data.flight_plan_name.trim() !== ''
                ) {
                  heading.textContent = `${data.flight_plan_name} — ${ferId}`;
                }
              })
              .catch(() => {
                // Retain the UUID-only heading if the lookup fails.
              });

            const state = document.createElement('div');
            state.className = 'rms-flight-state';

            const stage = document.createElement('div');
            stage.className = 'rms-flight-stage';
            stage.textContent = 'Stage: —';

            state.appendChild(stage);

            const telemetry = document.createElement('div');
            telemetry.className = 'rms-telemetry';

            const fields = new Map();

            const definitions = [
              ['latitude', 'Lat'],
              ['longitude', 'Lon'],
              ['armed', 'Armed'],

              ['relative_altitude_ft', 'Rel Alt'],
              ['absolute_altitude_ft', 'Abs Alt'],
              ['ground_speed_ft_s', 'Speed'],

              ['roll_degrees', 'Roll'],
              ['pitch_degrees', 'Pitch'],
              ['yaw_degrees', 'Yaw'],

              ['energy_health', 'Energy'],
              ['navigation_health', 'Nav'],
              ['vehicle_health', 'Vehicle'],

              ['battery_percent', 'Batt'],
              ['heartbeat_active', 'HB'],
            ];

            definitions.forEach(([key, label]) => {
              const field = document.createElement('div');
              const value = document.createElement('span');

              value.textContent = '—';

              field.append(`${label}: `, value);
              telemetry.appendChild(field);

              fields.set(key, value);
            });

            state.appendChild(telemetry);

            const output = document.createElement('div');
            output.className = 'rms-flight-output';

            const closeButton = document.createElement('button');
            closeButton.type = 'button';
            closeButton.className = 'rms-flight-close';
            closeButton.textContent = '×';
            closeButton.title = 'Close Flight Execution window';
            closeButton.setAttribute('aria-label', 'Close Flight Execution window');

            closeButton.addEventListener('click', () => {
              dismissedFlights.add(ferId);
              containers.delete(ferId);
              panel.remove();
            });

            panel.append(heading, closeButton, state, output);
            monitor.prepend(panel);

            const container = { state, stage, output, fields };

            containers.set(ferId, container);

            connectionStatus.textContent = 'Connected';

            return container;
          }

          function processMessage(data) {
            let message;

            try {
              message = JSON.parse(data);
            }
            catch (error) {
              console.error('Invalid RMS message');
              return;
            }

            if (
              !message ||
              typeof message.flight_execution_id !== 'string' ||
              !message.flight_execution_id.trim()
            ) {
              return;
            }

            if (dismissedFlights.has(message.flight_execution_id)) {
              return;
            }

            const { stage, output, fields } = getContainer(message.flight_execution_id);

            if (typeof message.navproxy_stage === 'string') {
              const stageName = message.navproxy_stage === 'pre_flight'
                ? 'Preflight'
                : message.navproxy_stage.replace(/_/g, ' ');

              stage.textContent = 'Stage: ' +
                stageName.charAt(0).toUpperCase() +
                stageName.slice(1);
            }
            let telemetryUpdated = false;

            fields.forEach((element, key) => {
              if (!Object.prototype.hasOwnProperty.call(message, key)) {
                return;
              }

              telemetryUpdated = true;

              const value = message[key];
              let display = '—';

              if (value !== null && value !== undefined) {
                switch (key) {
                  case 'latitude':
                  case 'longitude':
                    display = Number.isFinite(value)
                      ? value.toFixed(6) : '—';
                    break;

                  case 'relative_altitude_ft':
                    display = message.armed === true && Number.isFinite(value)
                      ? `${value.toFixed(0)} ft` : '—';
                    break;

                  case 'absolute_altitude_ft':
                    display = Number.isFinite(value)
                      ? `${value.toFixed(0)} ft` : '—';
                    break;

                  case 'ground_speed_ft_s':
                    display = Number.isFinite(value)
                      ? `${value.toFixed(1)} ft/s` : '—';
                    break;

                  case 'battery_percent':
                    display = Number.isFinite(value)
                      ? `${value.toFixed(0)}%` : '—';
                    break;

                  case 'roll_degrees':
                  case 'pitch_degrees':
                  case 'yaw_degrees':
                    display = Number.isFinite(value)
                      ? `${value.toFixed(1)}°` : '—';
                    break;

                  case 'armed':
                    display = value === true ? 'Yes'
                      : value === false ? 'No' : '—';
                    break;

                  case 'heartbeat_active':
                    display = value === true ? 'Active'
                      : value === false ? 'Inactive' : '—';
                    break;

                  default:
                    display = String(value);
                }
              }

              element.textContent = display;
            });

            if (telemetryUpdated && typeof message.message !== 'string') {
              return;
            }

            const entry = document.createElement('div');
            entry.className = 'rms-message';

            const observedAt = new Date(message.observed_at);

            const time = Number.isNaN(observedAt.getTime())
              ? '--:--:--'
              : observedAt.toLocaleTimeString('en-GB', {
                  hour12: false,
                });

            if (typeof message.message === 'string') {
              const timestamp = document.createElement('span');
              timestamp.className = 'rms-event-time';
              timestamp.textContent = time;

              entry.classList.add('rms-event');

              const content = document.createElement('span');
              content.textContent = message.message;

              const status = typeof message.event_status === 'string'
                ? message.event_status.toLowerCase()
                : '';

              switch (status) {
                case 'passed':
                  content.className = 'rms-event-passed';
                  break;

                case 'completed':
                  content.className = 'rms-event-completed';
                  break;

                case 'warning':
                  content.className = 'rms-event-warning';
                  break;

                case 'violation':
                case 'failed':
                  content.className = 'rms-event-failed';
                  break;
              }

              entry.append(timestamp, content);
            }
            else {
              entry.textContent = JSON.stringify(message);
            }

            output.appendChild(entry);
            output.scrollTop = output.scrollHeight;
          }

          async function consumeStream(response) {
            const reader = response.body.getReader();
            const decoder = new TextDecoder();

            let buffer = '';
            let dataLines = [];
            let eventType = '';

            try {
              while (!stopped) {
                const { value, done } = await reader.read();

                if (done) {
                  return;
                }

                buffer += decoder.decode(value, {
                  stream: true
                });

                let newline;

                while ((newline = buffer.indexOf('\n')) !== -1) {
                  let line = buffer.slice(0, newline);
                  buffer = buffer.slice(newline + 1);

                  if (line.endsWith('\r')) {
                    line = line.slice(0, -1);
                  }

                  if (line === '') {
                    if (dataLines.length) {
                      if (eventType === 'inactivity_timeout') {
                        closeForInactivity();
                        return;
                      }

                      processMessage(dataLines.join('\n'));
                      dataLines = [];
                    }

                    eventType = '';
                    continue;
                  }

                  if (line.startsWith(':')) {
                    continue;
                  }

                  if (line.startsWith('event:')) {
                    eventType = line.slice(6).trim();
                    continue;
                  }

                  if (line === 'data') {
                    dataLines.push('');
                  }
                  else if (line.startsWith('data:')) {
                    let data = line.slice(5);

                    if (data.startsWith(' ')) {
                      data = data.slice(1);
                    }

                    dataLines.push(data);
                  }
                }
              }
            }
            finally {
              reader.releaseLock();
            }
          }

          function scheduleReconnect(minimumDelay = 5000) {
            if (stopped || retryTimer !== null) {
              return;
            }

            const delay = Math.max(
              retryDelay,
              minimumDelay
            );

            console.log(
              'RMS reconnect scheduled in',
              delay / 1000,
              'seconds'
            );

            retryTimer = window.setTimeout(() => {
              retryTimer = null;
              connect();
            }, delay);

            retryDelay = Math.min(delay * 2, 60000);
          }

          function checkResponse(response, operation) {
            if (response.ok) {
              return;
            }

            const error = new Error(
              operation + ': HTTP ' + response.status
            );

            error.status = response.status;
            throw error;
          }

          async function connect() {
            if (stopped || controller !== null) {
              return;
            }

            const connection = new AbortController();
            controller = connection;

            let reconnect = false;
            let minimumDelay = 5000;

            try {
              const csrfResponse = await fetch(
                Drupal.url('session/token'),
                {
                  credentials: 'same-origin',
                  cache: 'no-store',
                  signal: connection.signal
                }
              );

              checkResponse(
                csrfResponse,
                'CSRF token request failed'
              );

              const csrfToken = await csrfResponse.text();

              const tokenResponse = await fetch(
                Drupal.url('rms/token'),
                {
                  method: 'POST',
                  credentials: 'same-origin',
                  cache: 'no-store',
                  headers: {
                    'X-CSRF-Token': csrfToken,
                    'Accept': 'application/json'
                  },
                  signal: connection.signal
                }
              );

              checkResponse(
                tokenResponse,
                'RMS authorization failed'
              );

              const authorization = await tokenResponse.json();

              if (
                typeof authorization.token !== 'string' ||
                !authorization.token ||
                typeof authorization.base_url !== 'string'
              ) {
                throw new Error(
                  'Invalid RMS authorization response'
                );
              }

              const streamUrl = new URL(
                authorization.base_url
              );

              if (streamUrl.protocol !== 'https:') {
                throw new Error('Invalid RMS service URL');
              }

              streamUrl.pathname =
                streamUrl.pathname.replace(/\/+$/, '') +
                '/api/rms/stream';

              const response = await fetch(
                streamUrl,
                {
                  method: 'GET',
                  credentials: 'omit',
                  cache: 'no-store',
                  redirect: 'error',
                  headers: {
                    'Authorization':
                      'Bearer ' + authorization.token,
                    'Accept': 'text/event-stream'
                  },
                  signal: connection.signal
                }
              );

              checkResponse(
                response,
                'RMS subscription failed'
              );

              const contentType =
                response.headers.get('Content-Type') || '';

              if (
                !contentType.toLowerCase()
                  .startsWith('text/event-stream') ||
                !response.body
              ) {
                throw new Error(
                  'Invalid RMS streaming response'
                );
              }

              if (stopped || connection.signal.aborted) {
                return;
              }

              monitor.replaceChildren();
              containers.clear();

              connectionStatus.textContent =
                'Connected — awaiting Flight Execution activity.';

              console.log('RMS connection opened');

              const connectedAt = Date.now();

              try {
                await consumeStream(response);
              }
              finally {
                if (Date.now() - connectedAt >= 60000) {
                  retryDelay = 5000;
                }
              }

              if (!stopped) {
                console.log('RMS connection closed');
                reconnect = true;
              }
            }
            catch (error) {
              if (stopped || connection.signal.aborted) {
                return;
              }

              console.error(
                'RMS connection failed:',
                error.message
              );
              if (
                error.status === 401 ||
                error.status === 403
              ) {
                connectionStatus.textContent =
                  'RMS authorization failed.';

                console.error(
                  'RMS automatic reconnection stopped'
                );
              }
              else {
                reconnect = true;

                if (error.status === 503) {
                  minimumDelay = 15000;
                }
              }
            }
            finally {
              connection.abort();

              if (controller === connection) {
                controller = null;
              }

              if (reconnect && !stopped) {
                connectionStatus.textContent =
                  'Connection interrupted — reconnecting…';

                scheduleReconnect(minimumDelay);
              }
            }
          }

          function stop() {
            stopped = true;

            if (retryTimer !== null) {
              window.clearTimeout(retryTimer);
              retryTimer = null;
            }

            if (controller !== null) {
              controller.abort();
            }
          }

          function closeForInactivity() {
            inactivityClosed = true;
            stop();

            monitor.replaceChildren();
            containers.clear();

            connectionStatus.textContent =
              'RMS subscription closed due to inactivity. Refresh this page to reconnect.';

            window.close();
          }

          function restore(event) {
            if (event.persisted && !inactivityClosed) {
              stopped = false;
              retryDelay = 5000;

              if (controller === null) {
                connect();
              }
              else {
                scheduleReconnect();
              }
            }
          }

          function dispose() {
            stop();

            connectionStatus.remove();

            window.removeEventListener('pagehide', stop);
            window.removeEventListener('pageshow', restore);

            sessions.delete(monitor);
          }

          sessions.set(monitor, dispose);

          window.addEventListener('pagehide', stop);
          window.addEventListener('pageshow', restore);

          connect();
        });
    },

    detach(context, settings, trigger) {
      if (trigger !== 'unload') {
        return;
      }

      once.remove(
        'dronenav-rms-monitor',
        '#dronenav-rms-monitor',
        context
      ).forEach((monitor) => {
        const dispose = sessions.get(monitor);

        if (dispose) {
          dispose();
        }
      });
    }
  };

})(Drupal, once);
