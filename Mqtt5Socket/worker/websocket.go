package main

import (
	"context"
	"errors"
	"net"
	"net/http"

	"github.com/coder/websocket"
)

func openWebSocket(socket net.Conn, address, path string, secure bool) (net.Conn, error) {
	scheme := "ws://"
	if secure {
		scheme = "wss://"
	}
	// Reuse the already opened direct connection and its existing TLS checks.
	dial := func(context.Context, string, string) (net.Conn, error) { return socket, nil }
	transport := &http.Transport{
		DialContext: dial, DialTLSContext: dial, MaxResponseHeaderBytes: 16 * 1024,
	}
	defer transport.CloseIdleConnections()
	client := &http.Client{
		Transport: transport,
		Timeout:   connectTimeout,
		CheckRedirect: func(*http.Request, []*http.Request) error {
			return http.ErrUseLastResponse
		},
	}
	conn, response, err := websocket.Dial(context.Background(), scheme+address+path, &websocket.DialOptions{
		HTTPClient: client, Subprotocols: []string{"mqtt"},
	})
	if err != nil {
		return nil, err
	}
	if conn.Subprotocol() != "mqtt" || len(response.Header.Values("Sec-WebSocket-Protocol")) != 1 {
		_ = conn.CloseNow()
		return nil, errors.New("broker did not negotiate the mqtt subprotocol")
	}

	// MQTT packets can cross WebSocket message boundaries. readFrame applies the MQTT packet limit.
	return websocket.NetConn(context.Background(), conn, websocket.MessageBinary), nil
}
