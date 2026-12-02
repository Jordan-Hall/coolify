#!/bin/sh
# test.sh IMAGE: what a hostile repository must not get. Each case runs in a fresh container, without BuildKit.
if [ -z "${INSIDE:-}" ]; then
    here=$(cd "$(dirname "$0")" && pwd); failed=0
    for case in plain ssh_untrusted ssh_trusted commit commit_lines ref protocol dockerignore planner_link planner_name planner_dangling nixpacks_secret nixpacks_link plan_link context_link; do
        if docker run --rm -e INSIDE="$case" -v "$here/test.sh:/test.sh:ro" --entrypoint sh "$1" /test.sh; then echo "ok   $case"; else echo "FAIL $case"; failed=1; fi
    done
    exit $failed
fi
export HOME=/tmp WORKSPACE=/tmp/w VARIABLES=/tmp/v CREDENTIALS=/tmp/c INLINE=/tmp/i RESULT=/tmp/result BUILD_PACK=dockerfile
mkdir -p /tmp/w /tmp/v/secrets /tmp/v/args /tmp/c /tmp/i /tmp/bin /tmp/repo /tmp/sub
export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t
# An ssh that runs the command here, and notes whether it had the key.
cat > /tmp/bin/ssh <<'S'
#!/bin/sh
[ ! -f /tmp/key ] || echo "key $*" >> /tmp/ssh.log
for last; do :; done
exec sh -c "$last"
S
chmod +x /tmp/bin/ssh; export PATH="/tmp/bin:$PATH"
save() { (cd "$1" && { [ -d .git ] || git init -q -b main; } && git add -A && git commit -qm one && git rev-parse HEAD); }
say() { coolify-build "$@" >/tmp/out 2>&1; }
refused() { grep -q "$1" /tmp/out || { cat /tmp/out; exit 1; }; }
echo 'FROM scratch' > /tmp/repo/Dockerfile
export REPOSITORY=file:///tmp/repo GIT_ALLOW_PROTOCOL=file:ssh:https
ssh_case() {
    echo key > /tmp/c/key; echo sub > /tmp/sub/file; save /tmp/sub >/dev/null
    (cd /tmp/repo && git init -q -b main && git -c protocol.file.allow=always submodule --quiet add file:///tmp/sub sub && git config -f .gitmodules submodule.sub.url ssh://git@host/tmp/sub)
    COMMIT=$(save /tmp/repo); export COMMIT REPOSITORY=ssh://git@host/tmp/repo UNTRUSTED="$1"
    say source
}
case "$INSIDE" in
    plain) COMMIT=$(save /tmp/repo); export COMMIT; say source && say plan && [ -f /tmp/w/plan/Dockerfile ] && [ ! -e /tmp/w/source/.git ] || { cat /tmp/out; exit 1; } ;;
    ssh_trusted) ssh_case 0 && [ -f /tmp/w/source/sub/file ] && grep -q '^key.*/tmp/sub' /tmp/ssh.log || { cat /tmp/out; exit 1; } ;;
    ssh_untrusted) ! ssh_case 1 && grep -q '^key.*/tmp/repo' /tmp/ssh.log && ! grep -q '^key.*/tmp/sub' /tmp/ssh.log && [ ! -e /tmp/key ] ;;
    commit) export COMMIT=--upload-pack=x; ! say source && refused 'is not a commit' ;;
    commit_lines) COMMIT=$(printf -- '--upload-pack=x\n%s' "$(save /tmp/repo)"); export COMMIT; ! say source && refused 'is not a commit' ;;
    ref) COMMIT=$(save /tmp/repo); export COMMIT GIT_REF=--upload-pack=x; ! say source && refused 'is not a reference' ;;
    protocol) COMMIT=$(save /tmp/repo); unset GIT_ALLOW_PROTOCOL; export COMMIT REPOSITORY='ext::sh -c id'; ! say source && refused "not allowed" ;;
    dockerignore) echo token > /tmp/v/secrets/A; ln -s /tmp/v/secrets/A /tmp/repo/Dockerfile.dockerignore
        COMMIT=$(save /tmp/repo); export COMMIT; say source; ! say plan && refused 'is a link' && [ ! -e /tmp/w/plan/Dockerfile.dockerignore ] ;;
    planner_name) ln -s /tmp/v/secrets/A "/tmp/repo/a
b"; COMMIT=$(save /tmp/repo); export COMMIT BUILD_PACK=nixpacks; say source; ! say plan && refused 'more than one line' ;;
    planner_dangling) ln -s /tmp/later /tmp/repo/a; COMMIT=$(save /tmp/repo); export COMMIT BUILD_PACK=nixpacks; say source; ! say plan && refused 'leads out of the repository' ;;
    nixpacks_link) echo '{"name":"a","scripts":{"start":"node a.js"}}' > /tmp/repo/package.json; ln -s missing/inside /tmp/repo/kept; mkdir /tmp/repo/sub; ln -s sub /tmp/repo/.nixpacks; printf verysecretvalue > /tmp/v/secrets/TOP
        COMMIT=$(save /tmp/repo); export COMMIT BUILD_PACK=nixpacks; say source && say plan || { cat /tmp/out; exit 1; }
        [ -L /tmp/w/plan/context.d/kept ] && [ ! -L /tmp/w/plan/context.d/.nixpacks ] && ! grep -rl verysecretvalue /tmp/w ;;
    planner_link) ln -s /tmp/v/secrets/A /tmp/repo/package.json; echo x > /tmp/v/secrets/A
        COMMIT=$(save /tmp/repo); export COMMIT; say source
        for BUILD_PACK in nixpacks railpack; do export BUILD_PACK; if say plan; then exit 1; fi; refused 'leads out of the repository'; done ;;
    nixpacks_secret) echo '{"name":"a","scripts":{"start":"node a.js"}}' > /tmp/repo/package.json; echo 1 > /tmp/repo/a.js; ln -s a.js /tmp/repo/b.js; printf verysecretvalue > /tmp/v/secrets/TOP
        COMMIT=$(save /tmp/repo); export COMMIT BUILD_PACK=nixpacks; say source && say plan || { cat /tmp/out; exit 1; }
        [ -f /tmp/w/plan/context.d/.nixpacks/Dockerfile ] && ! grep -rl verysecretvalue /tmp/w ;;
    plan_link) mkdir /tmp/other; echo /tmp/w/source > /tmp/other/context; mkdir /tmp/w/source; ln -s /tmp/other /tmp/w/plan; ! say build && refused 'the plan leads out' ;;
    context_link) mkdir -p /tmp/w/plan; echo verysecretvalue > /tmp/secret; ln -s /tmp/secret /tmp/w/plan/context; ! say build && refused 'the plan has no context' && ! grep -q verysecret /tmp/out ;;
esac
