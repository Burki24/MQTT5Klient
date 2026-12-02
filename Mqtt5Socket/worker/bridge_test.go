package main

import "testing"

func TestBridgeStatusSeparatesConcurrentFailures(t *testing.T) {
	const good = "local.symcon-111111111111111111111111"
	const badLogin = "local.symcon-222222222222222222222222"
	const badTLS = "local.symcon-333333333333333333333333"
	log := newBridgeLog(map[string]string{good: "good", badLogin: "login", badTLS: "tls"}, 100)
	for _, line := range []string{
		"101: Connecting bridge (step 1) good (127.0.0.1:1884)",
		"101: Connecting bridge login (127.0.0.1:1885)",
		"101: Connecting bridge tls (127.0.0.1:8883)",
		"102: OpenSSL Error [0]: certificate verify failed",
		"102: Client " + badTLS + " [(null):0] disconnected: protocol error.",
		"103: Received CONNACK on connection " + good + ".",
		"103: Bridge " + good + " sending UNSUBSCRIBE (Mid: 1, Topic: fixture/topic)",
		"104: Received CONNACK on connection " + badLogin + ".",
		"104: Connection Refused: Not authorized",
		"104: Client " + badLogin + " [(null):0] disconnected: connection closed by client.",
		"105: OpenSSL Error [0]: certificate verify failed",
		"105: Client unrelated disconnected due to protocol error.",
		"106: Connection Refused: bad user name or password",
		"107: Client " + badLogin + " closed its connection.",
	} {
		log.receive(line)
	}
	for id, expected := range map[string]bridgeState{
		good:     {State: "connected", Since: 103},
		badLogin: {State: "disconnected", Since: 104, Error: "authentication"},
		badTLS:   {State: "disconnected", Since: 102, Error: "tls"},
	} {
		if log.states[id] != expected {
			t.Errorf("unexpected state for %s: got %+v, want %+v", id, log.states[id], expected)
		}
	}
	log.receive("108: Bridge " + badLogin + " sending SUBSCRIBE (Mid: 2, Topic: fixture/topic)")
	if got := log.states[badLogin]; got != (bridgeState{State: "connected", Since: 108, Error: "authentication"}) {
		t.Fatalf("reconnect should change the timestamp and retain the last error: %+v", got)
	}
}
