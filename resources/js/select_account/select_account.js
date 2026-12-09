import React, { useState } from "react";
import ReactDOM from "react-dom";
import Avatar from "@material-ui/core/Avatar";
import Container from "@material-ui/core/Container";
import CssBaseline from "@material-ui/core/CssBaseline";
import Divider from "@material-ui/core/Divider";
import IconButton from "@material-ui/core/IconButton";
import List from "@material-ui/core/List";
import ListItem from "@material-ui/core/ListItem";
import ListItemAvatar from "@material-ui/core/ListItemAvatar";
import ListItemSecondaryAction from "@material-ui/core/ListItemSecondaryAction";
import ListItemText from "@material-ui/core/ListItemText";
import Typography from "@material-ui/core/Typography";
import CloseIcon from "@material-ui/icons/Close";
import PersonAddIcon from "@material-ui/icons/PersonAdd";
import Swal from "sweetalert2";
import { MuiThemeProvider, createTheme } from "@material-ui/core/styles";
import { removeAccount } from "./actions";

import styles from "./select_account.module.scss";

const SelectAccountPage = ({
  appLogo,
  appName,
  accounts: initialAccounts,
  removeAccountEndpoint,
  token,
  useAnotherUrl,
}) => {
  const [accounts, setAccounts] = useState(initialAccounts);
  // one removal at a time: concurrent requests would carry the same idp_acc cookie,
  // so the later response would bring back an account the earlier one removed
  const [removing, setRemoving] = useState(false);

  const handleRemove = (account) => {
    if (removing) return;
    setRemoving(true);
    removeAccount(removeAccountEndpoint, token, account.id)
      .then((remaining) => {
        if (remaining.length === 0) {
          window.location.href = useAnotherUrl;
          return;
        }
        setAccounts(remaining);
        setRemoving(false);
      })
      .catch(() => {
        setRemoving(false);
        Swal("Something went wrong!", "The account could not be removed.", "error");
      });
  };

  return (
    <Container component="main" maxWidth="xs" className={styles.main_container}>
      <CssBaseline />
      {/* same card anatomy as the login page, which every account row leads to */}
      <Container className={styles.accounts_container}>
        <div className={styles.inner_container}>
          <div className={styles.app_logo_container}>
            <img className={styles.app_logo} alt={appName} src={appLogo} />
          </div>
          {/* textPrimary: the inherited link/heading blue is 2.72:1 on white, under WCAG 1.4.3 */}
          <Typography component="h1" variant="h5" color="textPrimary">
            Choose an account
          </Typography>
          {appName && (
            <Typography variant="body2" color="textSecondary" className={styles.subtitle}>
              to continue to {appName}
            </Typography>
          )}
          <List>
            {accounts.map((account) => (
              <ListItem
                key={account.id}
                button
                disableGutters
                component="a"
                href={account.login_url}
                target="_self"
              >
                <ListItemAvatar>
                  {/* decorative: the name is the row's text, an alt would announce it twice */}
                  <Avatar alt="" src={account.pic} />
                </ListItemAvatar>
                <ListItemText
                  className={styles.account_text}
                  primary={account.full_name}
                primaryTypographyProps={{ color: "textPrimary" }}
                  secondary={account.username}
                />
                <ListItemSecondaryAction>
                  <IconButton
                    edge="end"
                    size="small"
                    aria-label={`Remove account ${account.username}`}
                    disabled={removing}
                    onClick={() => handleRemove(account)}
                  >
                    <CloseIcon fontSize="small" />
                  </IconButton>
                </ListItemSecondaryAction>
              </ListItem>
            ))}
            <Divider component="li" />
            <ListItem button disableGutters component="a" href={useAnotherUrl} target="_self">
              <ListItemAvatar>
                <Avatar>
                  <PersonAddIcon />
                </Avatar>
              </ListItemAvatar>
              <ListItemText primary={<Typography color="textPrimary">Use another account</Typography>} />
            </ListItem>
          </List>
        </div>
      </Container>
    </Container>
  );
};

const theme = createTheme({
  palette: {
    primary: {
      main: "#3fa2f7",
    },
  },
});

export { SelectAccountPage };

const root = document.querySelector("#root");
if (root && typeof config !== "undefined") {
  ReactDOM.render(
    <MuiThemeProvider theme={theme}>
      <SelectAccountPage {...config} />
    </MuiThemeProvider>,
    root
  );
}
