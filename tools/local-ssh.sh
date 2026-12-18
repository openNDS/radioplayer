#!/bin/sh
# Stand-in for ssh when testing deploy.sh locally:
#   RCP_SSH=tools/local-ssh.sh FAKE_HOME=/tmp/fakehome ./deploy.sh
# The first argument (the remote) is ignored; the command runs with HOME=$FAKE_HOME.
shift
HOME="${FAKE_HOME:?set FAKE_HOME}" exec sh -c "$1"
