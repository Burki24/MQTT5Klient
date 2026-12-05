package main

import (
	"bytes"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestPollBatchKeepsControlPacketsAndErrorsInOrder(t *testing.T) {
	first := []byte{0x30, 0x04, 0x00, 0x01, 'a', 0x00}
	second := []byte{0x31, 0x04, 0x00, 0x01, 'b', 0x00}
	qosTwo := []byte{0x34, 0x06, 0x00, 0x01, 'c', 0x00, 0x07, 0x00}
	relay := transport{ready: true, token: "test-token", incoming: make(chan frame, 5), held: make(map[uint16][]byte)}
	for _, wire := range [][]byte{first, second, qosTwo, first} {
		relay.incoming <- frame{wire: wire}
	}
	relay.incoming <- frame{err: "packet-size"}

	assertPollResponse(t, &relay, "/poll-batch", http.StatusPartialContent, append(bytes.Clone(first), second...))
	assertPollResponse(t, &relay, "/poll-batch", http.StatusOK, qosTwo)
	assertPollResponse(t, &relay, "/hold?id=7", http.StatusNoContent, nil)
	assertPollResponse(t, &relay, "/poll-batch", http.StatusOK, first)
	assertPollResponse(t, &relay, "/release?id=7&deliver=1", http.StatusOK, qosTwo)
	assertPollResponse(t, &relay, "/poll-batch", http.StatusBadGateway, []byte("packet-size"))
}

func TestPollBatchStopsAtPacketAndByteLimits(t *testing.T) {
	small := []byte{0x30, 0x04, 0x00, 0x01, 'a', 0x00}
	large := make([]byte, packetLimit)
	large[0] = 0x30
	relay := transport{ready: true, token: "test-token", incoming: make(chan frame, pollBatchLimit+2)}
	for i := 0; i < pollBatchLimit+1; i++ {
		relay.incoming <- frame{wire: small}
	}
	relay.incoming <- frame{wire: large}
	close(relay.incoming)

	assertPollResponse(t, &relay, "/poll-batch", http.StatusPartialContent, bytes.Repeat(small, pollBatchLimit))
	assertPollResponse(t, &relay, "/poll-batch", http.StatusOK, small)
	assertPollResponse(t, &relay, "/poll", http.StatusOK, large)
	assertPollResponse(t, &relay, "/poll-batch", http.StatusBadGateway, []byte("tcp-closed"))
}

func assertPollResponse(t *testing.T, relay *transport, path string, status int, wire []byte) {
	t.Helper()
	request := httptest.NewRequest(http.MethodPost, path, nil)
	request.Header.Set("Authorization", "Bearer test-token")
	response := httptest.NewRecorder()
	relay.ServeHTTP(response, request)
	if response.Code != status || !bytes.Equal(response.Body.Bytes(), wire) {
		t.Fatalf("%s: got status %d and %d bytes, want status %d and %d bytes", path, response.Code, response.Body.Len(), status, len(wire))
	}
}
