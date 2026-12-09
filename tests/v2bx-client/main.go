// Talks to a running panel the way a V2bX node in service does, with V2bX's
// own panel client, and prints what that client made of the answers.
//
// run.sh starts the panel, runs this and compares the output with expected.json.
package main

import (
	"context"
	"encoding/json"
	"flag"
	"fmt"
	"os"
	"reflect"
	"sort"

	"github.com/InazumaV/V2bX/api/panel"
	"github.com/InazumaV/V2bX/conf"
)

type node struct {
	ID   int
	Type string
}

// The nodes panel.php seeds, by the type each V2bX is configured with.
var nodes = []node{
	{1, "vless"}, {2, "vless"}, {3, "vmess"}, {4, "trojan"},
	{5, "shadowsocks"}, {6, "hysteria2"}, {7, "tuic"}, {8, "anytls"},
}

type seenNode struct {
	Node   string
	Config *panel.NodeInfo
	Users  []panel.UserInfo
}

type seen struct {
	Nodes   []seenNode
	Devices []map[int]int
}

func stop(format string, args ...any) {
	fmt.Fprintf(os.Stderr, format+"\n", args...)
	os.Exit(1)
}

func client(host, token string, n node) *panel.Client {
	c, err := panel.New(&conf.ApiConfig{APIHost: host, Key: token, NodeID: n.ID, NodeType: n.Type, Timeout: 20})
	if err != nil {
		stop("node %d %s: %v", n.ID, n.Type, err)
	}
	return c
}

func main() {
	host := flag.String("panel", "", "the panel's address, like http://127.0.0.1:8000")
	token := flag.String("token", "", "the panel's node token")
	flag.Parse()
	if *host == "" || *token == "" {
		stop("usage: v2bx-client -panel http://127.0.0.1:8000 -token TOKEN")
	}
	ctx := context.Background()
	out := seen{}
	clients := map[int]*panel.Client{}

	for _, n := range nodes {
		c := client(*host, *token, n)
		clients[n.ID] = c
		name := fmt.Sprintf("%d %s", n.ID, n.Type)

		// What a node does when it starts, and again every pull interval.
		config, err := c.GetNodeInfo()
		if err != nil || config == nil {
			stop("%s: V2bX could not read its configuration: %v", name, err)
		}
		if again, err := c.GetNodeInfo(); err != nil || again != nil {
			stop("%s: an unchanged configuration was not answered as unchanged: %v %v", name, again, err)
		}
		users, err := c.GetUserList()
		if err != nil || users == nil {
			stop("%s: V2bX could not read its users: %v", name, err)
		}
		if again, err := c.GetUserList(); err != nil || again != nil {
			stop("%s: an unchanged user list was not answered as unchanged: %d users, %v", name, len(again), err)
		}
		sort.Slice(users, func(i, j int) bool { return users[i].Id < users[j].Id })
		out.Nodes = append(out.Nodes, seenNode{Node: name, Config: config, Users: users})
	}

	// A node that is not the panel's must get nothing it could run with.
	for what, c := range map[string]*panel.Client{
		"a wrong token":            client(*host, *token+"x", nodes[0]),
		"a node of another type":   client(*host, *token, node{1, "trojan"}),
		"a node that is not there": client(*host, *token, node{999, "vless"}),
	} {
		if config, err := c.GetNodeInfo(); err == nil {
			stop("%s was given a configuration: %+v", what, config)
		}
		if users, err := c.GetUserList(); err == nil {
			stop("%s was given %d users", what, len(users))
		}
		if err := c.ReportUserTraffic([]panel.UserTraffic{{UID: 3, Upload: 1, Download: 1}}); err == nil {
			stop("%s had its traffic report accepted", what)
		}
	}

	// Traffic. V2bX reports carry no batch identity: the same numbers twice are two reports.
	report := []panel.UserTraffic{{UID: 1, Upload: 1000, Download: 2000}, {UID: 2, Upload: 300, Download: 400}}
	for range 2 {
		if err := clients[1].ReportUserTraffic(report); err != nil {
			stop("the panel refused a traffic report: %v", err)
		}
	}
	if err := clients[4].ReportUserTraffic([]panel.UserTraffic{{UID: 1, Upload: 10, Download: 20}}); err != nil {
		stop("the panel refused a traffic report: %v", err)
	}

	// Devices. Every report is the node's whole list; the answer counts each
	// user the report touched across all nodes.
	devices := func(id int, online map[int][]string, want map[int]int) {
		got, err := clients[id].ReportNodeOnlineUsersWithDeltaCtx(ctx, &online)
		if err != nil {
			stop("the panel refused the devices of node %d: %v", id, err)
		}
		if !reflect.DeepEqual(got, want) {
			stop("node %d reported %v and was told %v, expected %v", id, online, got, want)
		}
		out.Devices = append(out.Devices, got)
	}
	limited := func(want map[int]int) {
		// Only users with a device limit are listed.
		for _, id := range []int{1, 4} {
			got, err := clients[id].GetUserAlive()
			if err != nil {
				stop("node %d could not read the device counts: %v", id, err)
			}
			if !reflect.DeepEqual(got, want) {
				stop("node %d read device counts %v, expected %v", id, got, want)
			}
		}
		out.Devices = append(out.Devices, want)
	}
	devices(1, map[int][]string{1: {"198.51.100.1", "198.51.100.2"}, 2: {"198.51.100.3"}}, map[int]int{1: 2, 2: 1})
	devices(4, map[int][]string{1: {"198.51.100.9"}, 3: {"198.51.100.4"}}, map[int]int{1: 3, 3: 1})
	limited(map[int]int{1: 3, 3: 1})
	// User 1 left node 1.
	devices(1, map[int][]string{2: {"198.51.100.3"}}, map[int]int{1: 1, 2: 1})
	limited(map[int]int{1: 1, 3: 1})

	text, err := json.MarshalIndent(out, "", "  ")
	if err != nil {
		stop("%v", err)
	}
	fmt.Println(string(text))
}
